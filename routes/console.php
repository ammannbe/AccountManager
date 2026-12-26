<?php

use App\Accounts\PersonRegister;
use App\Accounts\PersonRegisterCsv;
use App\Accounts\PruneInvitations;
use App\Accounts\UsernameGenerator;
use App\Announcements\Announcements;
use App\Audit\Audit;
use App\Avatars\Avatars;
use App\Avatars\EmbyAvatarImport;
use App\Billing\Billing;
use App\Billing\BillingException;
use App\Connectors\ConnectorException;
use App\Connectors\Connectors;
use App\Connectors\Emby\WizarrAdoption;
use App\Connectors\EmbyConnector;
use App\Entitlements\Entitlements;
use App\Enums\AccountStatus;
use App\Enums\ConnectorRunStatus;
use App\Enums\LinkSource;
use App\Enums\SubscriptionStatus;
use App\Identity\IdentityProvider;
use App\Jobs\SyncUserGroups;
use App\Models\ConnectorRun;
use App\Models\HouseholdInvitation;
use App\Models\Registration;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\ServiceUser;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Quitto\Quitto;
use App\Quitto\QuittoCustomers;
use App\Quitto\QuittoException;
use App\Quitto\QuittoSync;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

use function Laravel\Prompts\password;

Artisan::command('accounts:make-admin {email} {--password : Also set a password for the local emergency login}', function (string $email) {
    $user = User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->first()
        ?? new User(['email' => mb_strtolower($email), 'name' => Str::before($email, '@')]);

    // Admins win over moderators: the level goes.
    $user->is_admin = true;
    $user->moderator_level = null;
    $user->email_verified_at ??= now();

    if ($this->option('password')) {
        $user->password = password(label: 'Password', required: true, validate: ['password' => 'min:12']);
    }

    $user->save();

    $this->info("{$user->email} is an admin now.");
})->purpose('Make a user an admin (created if unknown), optionally with a local emergency password');

Artisan::command('accounts:import {--dry-run : Only show what would change}', function (IdentityProvider $provider) {
    if (! $provider->manages()) {
        $this->error('The identity provider is managed by hand (IDENTITY_DRIVER=manual).');

        return 1;
    }

    $services = Service::query()->whereNotNull('access_group')->get()->keyBy('access_group');
    $dryRun = (bool) $this->option('dry-run');

    foreach ($provider->users() as $identity) {
        if ($identity->email === null) {
            $this->warn("Skipped {$identity->name}: no email address.");

            continue;
        }

        $user = User::query()->where('oidc_sub', $identity->id)->first()
            ?? User::query()->whereRaw('LOWER(email) = ?', [mb_strtolower($identity->email)])->first();

        if ($user && $user->oidc_sub !== null && $user->oidc_sub !== $identity->id) {
            $this->warn("Skipped {$identity->email}: linked to another identity.");

            continue;
        }

        $groups = array_values(array_filter($identity->groups, fn (string $group): bool => $services->has($group)));
        $this->line(sprintf('%s %s (%s)', $user ? 'link' : 'create', $identity->email, $groups === [] ? 'no services' : implode(', ', $groups)));

        if ($dryRun) {
            continue;
        }

        $user ??= new User(['email' => mb_strtolower($identity->email), 'name' => $identity->name ?: Str::before($identity->email, '@')]);
        $user->oidc_sub = $identity->id;
        $user->email_verified_at ??= now();
        $user->save();

        foreach ($groups as $group) {
            ServiceAccount::query()->firstOrCreate(
                ['user_id' => $user->id, 'service_id' => $services[$group]->id],
                ['status' => AccountStatus::Active, 'approved_at' => now()],
            );
        }
    }

    return 0;
})->purpose('Import the users of the identity provider and their service groups');

Artisan::command('accounts:sync-groups', function () {
    $users = User::query()->whereNotNull('oidc_sub')->get();

    $users->each(fn (User $user) => SyncUserGroups::dispatchSync($user));

    $this->info("Synced the groups of {$users->count()} user(s).");
})->purpose('Set the groups of all linked users in the identity provider');

Artisan::command('registrations:prune', function () {
    $pruned = Registration::query()
        ->where(fn ($query) => $query
            ->where('expires_at', '<', now())
            ->orWhere('confirmed_at', '<', now()->subDays(30)))
        ->delete();

    $this->info("Pruned {$pruned} registration(s).");
})->purpose('Delete expired and old confirmed registrations');

Artisan::command('invitations:prune', function (PruneInvitations $prune) {
    $result = $prune();

    $this->info("Deleted {$result['deleted']} expired or revoked invitation(s), cleared the link of {$result['cleared']} old redeemed one(s).");
})->purpose('Delete invitations that were not redeemed after the grace period (never persons, identities or accounts)');

Artisan::command('households:prune', function () {
    $invitations = HouseholdInvitation::query()
        ->where(fn ($query) => $query
            ->where('expires_at', '<', now()->subDays(30))
            ->orWhere('accepted_at', '<', now()->subDays(30)))
        ->delete();

    $deliveries = WebhookDelivery::query()->where('created_at', '<', now()->subDays(30))->delete();

    $this->info("Pruned {$invitations} invitation(s) and {$deliveries} webhook delivery(ies).");
})->purpose('Delete old household invitations and webhook deliveries (older than 30 days)');

Artisan::command('entitlements:refresh {--all : Recompute the entitlements of every linked user}', function (Entitlements $entitlements) {
    // Subscriptions past their end are ended (the observer sends the new entitlements).
    $expired = Subscription::query()->where('status', SubscriptionStatus::Active)->where('ends_at', '<=', now())->get();
    $expired->each(fn (Subscription $subscription) => $subscription->update(['status' => SubscriptionStatus::Ended]));

    // Subscriptions that started since the last runs (a day back, in case runs were missed); unchanged snapshots send nothing.
    $userIds = $this->option('all')
        ? User::query()->whereNotNull('oidc_sub')->pluck('id')
        : Subscription::query()->where('status', SubscriptionStatus::Active)->whereBetween('starts_at', [now()->subDay(), now()])->pluck('user_id');

    $entitlements->refreshUsers(array_map('intval', $userIds->all()));

    $this->info("Ended {$expired->count()} subscription(s), checked {$userIds->unique()->count()} user(s).");
})->purpose('End expired subscriptions and send the entitlements of subscriptions that started');

Artisan::command('billing:run', function (Billing $billing) {
    if (! $billing->available()) {
        $this->info('Billing is switched off (BILLING_ENABLED=false): nothing to do.');

        return 0;
    }

    if (! $billing->enabled()) {
        $this->warn('Billing is disabled (BILLING_CREDITOR_IBAN is not set): no invoices are created.');
    }

    try {
        $run = $billing->run();
    } catch (BillingException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }

    $this->info("Created {$run->created} invoice(s), sent {$run->issued}, {$run->overdue} became overdue, sent {$run->reminded} reminder(s).");

    return 0;
})->purpose('Create the invoices of due subscription periods, send them, mark overdue invoices and send reminders');

Artisan::command('connectors:check', function (Connectors $connectors) {
    $errors = $connectors->check();

    foreach ($errors as $error) {
        $this->error($error);
    }

    $this->info($errors === [] ? 'Checked the external services.' : 'Checked the external services, '.count($errors).' failed.');

    return $errors === [] ? 0 : 1;
})->purpose('Check the external services, e.g. list the Emby users in «Users per service»');

Artisan::command('connectors:adopt-wizarr {service : Key of the Emby service} {--dry-run : Only show what would change}', function (WizarrAdoption $adoption) {
    $key = $this->argument('service');
    $service = is_string($key) ? Service::query()->where('key', $key)->first() : null;

    if ($service === null) {
        $this->error('Unknown service.');

        return 1;
    }

    $dryRun = (bool) $this->option('dry-run');

    try {
        $result = $adoption->run($service, $dryRun);
    } catch (ConnectorException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }

    foreach (['adopted' => 'Linked with the Emby user', 'reset' => 'Without a Wizarr user', 'unmatched' => 'Not found, unchanged'] as $key => $title) {
        $this->line("{$title}: ".count($result[$key]));

        foreach ($result[$key] as $line) {
            $this->line("  {$line}");
        }
    }

    $this->info($dryRun ? 'Dry run: nothing was changed. Run it without --dry-run to apply.' : 'Applied.');

    return $result['unmatched'] === [] ? 0 : 2;
})->purpose('Link the accounts of the former Wizarr connector with their Emby users (never deleted later)');

Artisan::command('connectors:prune', function () {
    // Failed runs stay for the admins, everything else 90 days.
    $pruned = ConnectorRun::query()
        ->where('status', '!=', ConnectorRunStatus::Failed)
        ->where('created_at', '<', now()->subDays(90))
        ->delete();

    $this->info("Pruned {$pruned} connector run(s).");
})->purpose('Delete connector runs older than 90 days (failed runs are kept)');

Artisan::command('quitto:sync {--full : Load all invoices of the linked customers and remove those Quitto no longer has}', function (Quitto $quitto, QuittoSync $sync) {
    if (! $quitto->enabled()) {
        $this->info('Quitto is off (QUITTO_ENABLED or QUITTO_TOKEN is not set): nothing to do.');

        return 0;
    }

    try {
        $result = $sync->run((bool) $this->option('full'));
    } catch (QuittoException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }

    $this->info($result['full']
        ? "Full sync of {$result['users']} linked user(s): stored {$result['stored']} invoice(s), removed {$result['removed']}."
        : "Stored {$result['stored']} changed invoice(s).");

    return 0;
})->purpose('Update the local copies of the Quitto invoices of linked users');

Artisan::command('quitto:link {--apply : Link the matches (without it only shows them)}', function (Quitto $quitto, QuittoCustomers $customers) {
    if (! $quitto->enabled()) {
        $this->error('Quitto is off (QUITTO_ENABLED or QUITTO_TOKEN is not set).');

        return 1;
    }

    $apply = (bool) $this->option('apply');
    $linked = 0;

    foreach (User::query()->whereNull('quitto_customer_id')->orderBy('id')->get() as $user) {
        try {
            $candidates = array_values(array_filter($customers->candidates($user), fn (array $candidate): bool => $candidate['linked_user_id'] === null));
        } catch (QuittoException $exception) {
            $this->error(($user->email ?? $user->adminLabel()).": {$exception->getMessage()}");

            return 1;
        }

        if ($candidates === []) {
            continue;
        }

        if (count($candidates) > 1) {
            $this->warn('Skipped '.($user->email ?? $user->adminLabel()).': '.count($candidates).' customers match, link by hand on the user page.');

            continue;
        }

        $customer = $candidates[0]['customer'];
        $this->line(sprintf('link %s → customer %d %s (by %s)', $user->email ?? $user->adminLabel(), $customer['id'], $customer['display_name'] ?? '', $candidates[0]['match']));

        if (! $apply) {
            continue;
        }

        try {
            foreach ($customers->link($user, (int) $customer['id']) as $warning) {
                $this->warn("  {$warning}");
            }
            $linked++;
        } catch (QuittoException $exception) {
            $this->error("  {$exception->getMessage()}");
        }
    }

    $this->info($apply ? "Linked {$linked} user(s)." : 'Dry run: nothing changed. Run with --apply to link.');

    return 0;
})->purpose('Link users without a Quitto customer by external reference or email (dry run unless --apply)');

Artisan::command('quitto:prune', function () {
    // Quitto retries for about 3 hours and keeps its log 30 days.
    $pruned = DB::table('quitto_webhook_deliveries')->where('created_at', '<', now()->subDays(30))->delete();

    $this->info("Pruned {$pruned} Quitto webhook delivery(ies).");
})->purpose('Delete Quitto webhook deliveries older than 30 days');

Artisan::command('announcements:publish', function (Announcements $announcements) {
    $count = $announcements->publishDue();

    $this->info("Announced {$count} announcement(s) that went live.");
})->purpose('Send announcements.changed for scheduled announcements whose publish time has passed');

Artisan::command('service-users:import-csv {file : CSV from «Export CSV» in «Users per service»} {--dry-run : Only check the file and show what would change}', function (PersonRegisterCsv $csv, string $file) {
    if (! is_file($file) || ! is_readable($file)) {
        $this->error("Cannot read {$file}.");

        return 1;
    }

    if (filesize($file) > PersonRegisterCsv::MAX_BYTES) {
        $this->error('The file is larger than '.(PersonRegisterCsv::MAX_BYTES / 1024 / 1024).' MB.');

        return 1;
    }

    $result = $csv->import((string) file_get_contents($file), dryRun: (bool) $this->option('dry-run'));

    foreach ($result->errorLines() as $error) {
        $this->error($error);
    }

    foreach ($result->notes as $note) {
        $this->warn($note);
    }

    $result->errors === [] ? $this->info($result->summary()) : $this->warn($result->summary());

    return $result->errors === [] ? 0 : 1;
})->purpose('Create or assign persons from an edited CSV of the reported users (all or nothing)');

Artisan::command('service-users:reconcile-links {--dry-run : Only show what would change}', function (PersonRegister $register) {
    $dryRun = (bool) $this->option('dry-run');
    $counts = [PersonRegister::IDENTITY_SAME => 0, PersonRegister::IDENTITY_REPLACED => 0, PersonRegister::IDENTITY_UNKNOWN => 0];

    $this->line($dryRun ? 'Dry run: nothing is changed.' : 'Applying the identity rule to the stored links.');

    // Only rows with an identity and a stored link (auto, manual or detached); the rule is idempotent:
    // a dropped link is computed afterwards, so a second run finds nothing.
    ServiceUser::query()
        ->with('service:id,key')
        ->whereNotNull('oidc_sub')
        ->where(fn ($query) => $query->whereNotNull('user_id')->orWhere('link_source', LinkSource::Manual))
        ->chunkById(500, function ($serviceUsers) use ($register, $dryRun, &$counts): void {
            foreach ($serviceUsers as $serviceUser) {
                $previous = $serviceUser->user_id;
                $outcome = $register->followIdentity($serviceUser, $dryRun);

                if (! isset($counts[$outcome])) {
                    continue;
                }

                $counts[$outcome]++;

                if ($outcome === PersonRegister::IDENTITY_REPLACED) {
                    $this->line(sprintf('%s %s/%s: person %s → identity', $dryRun ? 'Would replace' : 'Replaced', $serviceUser->service->key, $serviceUser->external_id, $previous ?? 'detached'));
                }
            }
        });

    $this->info(sprintf(
        '%s: %d same person (link becomes computed), %d replaced by the identity, %d identity without person (link kept).',
        $dryRun ? 'Would change' : 'Changed',
        $counts[PersonRegister::IDENTITY_SAME],
        $counts[PersonRegister::IDENTITY_REPLACED],
        $counts[PersonRegister::IDENTITY_UNKNOWN],
    ));
})->purpose('Let the identity (oidc_sub) of reported users beat their stored person links (once after a deploy)');

Artisan::command('audit:prune {--months=24 : Keep the entries of this many months}', function (Audit $audit) {
    $months = max(1, (int) $this->option('months'));
    $pruned = $audit->prune($months);

    $this->info("Pruned {$pruned} audit entry(ies) older than {$months} months.");
})->purpose('Delete audit log entries older than 24 months');

Artisan::command('avatars:sync {--user= : Only this person (id)} {--dry-run : Only show what would be sent} {--force : Also send to targets that already have the current picture}', function (Avatars $avatars) {
    $dryRun = (bool) $this->option('dry-run');
    $query = User::query()->orderBy('id');

    if ($this->option('user') !== null) {
        $query->whereKey((int) $this->option('user'));
    } else {
        // Persons with a picture to send, and persons whose removal may not have gone through.
        $query->where(fn ($persons) => $persons->whereNotNull('avatar_consent_at')->orWhereHas('avatarSyncs'));
    }

    $queued = 0;

    foreach ($query->cursor() as $person) {
        $due = $avatars->due($person, (bool) $this->option('force'));

        foreach ($due as $target) {
            $this->line(($dryRun ? 'Would ' : '')."{$target['action']} #{$person->id} → {$target['label']}");
        }

        if (! $dryRun) {
            $avatars->dispatchDue($person, $due);
        }

        $queued += count($due);
    }

    $this->info(($dryRun ? 'Dry run: ' : '')."{$queued} avatar sync(s) ".($dryRun ? 'due.' : 'queued.'));
})->purpose('Send person avatars to the identity provider and the Emby users where they are missing');

Artisan::command('avatars:import-emby {service : Key of the Emby service} {--dry-run : Only show what would be taken over}', function (EmbyAvatarImport $import, string $service) {
    $model = Service::query()->where('key', $service)->first();

    if ($model === null || $model->connector !== EmbyConnector::KEY) {
        $this->error("No Emby service with the key {$service}.");

        return 1;
    }

    $dryRun = (bool) $this->option('dry-run');
    $counts = [];

    foreach ($import->candidates($model) as $account) {
        try {
            $result = $import->import($account, $dryRun);
        } catch (ConnectorException $exception) {
            $result = ['outcome' => 'failed', 'message' => $exception->getMessage()];
        }

        $counts[$result['outcome']] = ($counts[$result['outcome']] ?? 0) + 1;
        $this->line("#{$account->user_id}: {$result['outcome']} ({$result['message']})");
    }

    $summary = collect($counts)->map(fn (int $count, string $outcome): string => "{$outcome} {$count}")->implode(', ');
    $this->info(($dryRun ? 'Dry run: ' : '').($summary !== '' ? $summary : 'nothing to take over').'. Taken over pictures wait for an admin to confirm the consent.');

    return 0;
})->purpose('Take over the pictures of Emby users as avatars of persons without one (consent open, not distributed)');

Schedule::command('announcements:publish')->everyMinute()->withoutOverlapping();
Schedule::command('entitlements:refresh')->everyFifteenMinutes();
Schedule::command('connectors:check')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('connectors:prune')->daily();
Schedule::command('billing:run')->dailyAt('06:00')->withoutOverlapping();
Schedule::command('registrations:prune')->daily();
Schedule::command('invitations:prune')->daily();
Schedule::command('households:prune')->daily();
Schedule::command('quitto:sync')->hourly()->withoutOverlapping();
Schedule::command('quitto:sync --full')->dailyAt('03:30')->withoutOverlapping();
Schedule::command('quitto:prune')->daily();
Schedule::command('audit:prune')->daily();

Artisan::command('accounts:backfill-usernames {--dry-run : Only show the proposals (default)} {--apply : Set first name, last name and username}', function (UsernameGenerator $generator) {
    $apply = (bool) $this->option('apply') && ! $this->option('dry-run');

    $this->line($apply ? 'Setting usernames.' : 'Dry run: nothing is changed (use --apply to set the proposals).');
    $this->line('The identity provider is not touched: existing usernames there stay as they are.');

    $proposed = 0;
    $manual = [];
    /** @var array<string, true> $planned */
    $planned = [];

    // Never overwrites a username; persons whose name is not exactly "first last" are listed.
    foreach (User::query()->whereNull('username')->orderBy('id')->lazyById() as $user) {
        $names = $user->hasCompleteName() ? [(string) $user->first_name, (string) $user->last_name] : UsernameGenerator::split($user->name);
        $suggestion = $names === null ? null : $generator->suggest($names[0], $names[1], $user);

        if ($suggestion === null || ! $suggestion->available() || isset($planned[(string) $suggestion->username])) {
            $manual[] = [$user->id, $user->name, $suggestion === null
                ? 'name is not exactly first and last name'
                : (isset($planned[(string) $suggestion->username]) ? 'same username as another person of this run' : $suggestion->message)];

            continue;
        }

        $planned[(string) $suggestion->username] = true;
        $proposed++;
        $this->line(sprintf('%s #%d %s → %s', $apply ? 'set' : 'propose', $user->id, $user->name, $suggestion->username));

        if ($apply) {
            $user->first_name = $names[0];
            $user->last_name = $names[1];
            $user->username = $suggestion->username;
            $user->usernameSource = 'backfill';
            $user->save();
        }
    }

    if ($manual !== []) {
        $this->warn(count($manual).' person(s) need a username by hand (person page, admins only):');
        $this->table(['ID', 'Name', 'Reason'], $manual);
    }

    $this->info(sprintf('%d username(s) %s, %d for manual handling.', $proposed, $apply ? 'set' : 'proposed', count($manual)));

    return 0;
})->purpose('Propose (dry run) or set first name, last name and username for existing persons named "first last"');
