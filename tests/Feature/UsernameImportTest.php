<?php

namespace Tests\Feature;

use App\Accounts\PersonRegister;
use App\Accounts\PersonRegisterCsv;
use App\Enums\AuditAction;
use App\Enums\ModeratorLevel;
use App\Identity\IdentityUser;
use App\Models\AuditLog;
use App\Models\Service;
use App\Models\ServiceUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\PendingCommand;
use Tests\Fakes\FakeIdentityProvider;
use Tests\TestCase;

class UsernameImportTest extends TestCase
{
    use RefreshDatabase;

    private Service $shopping;

    private FakeIdentityProvider $idp;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        Notification::fake();
        $this->idp = $this->fakeIdentityProvider();
        $this->shopping = Service::factory()->create(['key' => 'shoppinglist', 'name' => 'Shoppinglist']);
    }

    private function report(string $id, ?string $email, ?string $name): ServiceUser
    {
        return ServiceUser::query()->create([
            'service_id' => $this->shopping->id,
            'external_id' => $id,
            'email' => $email,
            'name' => $name,
            'synced_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function named(string $username, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->username = $username;
        $user->save();

        return $user;
    }

    /**
     * @param  list<string>  $header
     * @param  list<list<string>>  $rows
     */
    private function file(array $header, array $rows): string
    {
        return implode("\n", [implode(';', $header), ...array_map(fn (array $row): string => implode(';', $row), $rows)])."\n";
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function backfill(array $parameters = []): PendingCommand
    {
        $command = $this->artisan('accounts:backfill-usernames', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    public function test_the_import_splits_two_token_names_and_proposes_the_username(): void
    {
        $this->named('anna.muster', ['email' => 'other@example.test']);
        $this->idp->users['idp-9'] = new IdentityUser('idp-9', 'x@example.test', 'X', username: 'carla.beispiel');
        $ben = $this->report('1', 'ben@example.test', 'Ben Müller');
        $anna = $this->report('2', 'anna@example.test', 'Anna Muster');
        $three = $this->report('3', 'three@example.test', 'Anna Maria Muster');
        $carla = $this->report('4', 'carla@example.test', 'Carla Beispiel');
        $twin = $this->report('5', null, 'Ben Müller');

        $dry = app(PersonRegister::class)->import([$ben, $anna, $three, $carla, $twin], dryRun: true);
        $this->assertCount(5, $dry->created);
        $this->assertCount(4, $dry->withoutUsername);
        $this->assertStringContainsString('belongs to another person', $dry->usernameLines()[0]);
        $this->assertSame(1, User::query()->count());

        $result = app(PersonRegister::class)->import([$ben, $anna, $three, $carla, $twin]);

        $this->assertCount(5, $result->created);
        $person = User::query()->where('email', 'ben@example.test')->firstOrFail();
        $this->assertSame(['Ben', 'Müller', 'Ben Müller', 'ben.mueller'], [$person->first_name, $person->last_name, $person->name, $person->username]);
        $this->assertNull(User::query()->where('email', 'anna@example.test')->value('username'));
        $this->assertNull(User::query()->where('email', 'three@example.test')->value('first_name'));
        $this->assertNull(User::query()->where('email', 'carla@example.test')->value('username'));
        // Two new persons of one import never get the same username.
        $this->assertSame(1, User::query()->where('username', 'ben.mueller')->count());
        $log = AuditLog::query()->where('action', AuditAction::UsernameChanged)->latest('id')->firstOrFail();
        $this->assertSame(['from' => null, 'to' => 'ben.mueller', 'source' => 'import'], $log->context);
        $this->assertSame([], $this->idp->requestedUsernames);
    }

    public function test_the_csv_reads_the_optional_name_columns_and_generates_usernames(): void
    {
        $this->report('1', 'a@example.test', 'A');
        $this->report('2', 'b@example.test', 'B');
        $this->report('3', 'c@example.test', 'C');
        $this->named('taken.name', ['email' => 'taken@example.test']);
        $header = [...PersonRegisterCsv::COLUMNS, ...PersonRegisterCsv::OPTIONAL_COLUMNS];

        $result = app(PersonRegisterCsv::class)->import($this->file($header, [
            ['shoppinglist', '1', '', '', 'jan@example.test', '', 'Jan', 'van der Berg', ''],
            ['shoppinglist', '2', '', '', 'eva@example.test', 'Eva Beispiel', '', '', ''],
            ['shoppinglist', '3', '', '', 'tina@example.test', 'Tina Taken', 'Taken', 'Name', ''],
        ]));

        $this->assertTrue($result->applied(), implode(' ', $result->errorLines()));
        $this->assertSame('jan.van-der-berg', User::query()->where('email', 'jan@example.test')->value('username'));
        $this->assertSame('Jan van der Berg', User::query()->where('email', 'jan@example.test')->value('name'));
        $this->assertSame('eva.beispiel', User::query()->where('email', 'eva@example.test')->value('username'));
        $this->assertNull(User::query()->where('email', 'tina@example.test')->value('username'));
        $this->assertCount(1, $result->notes);
        $this->assertStringStartsWith('Line 4: New person without username', $result->notes[0]);
    }

    public function test_only_admins_and_the_console_set_usernames_through_the_csv(): void
    {
        $this->report('1', 'a@example.test', 'A');
        $this->report('2', 'b@example.test', 'B');
        $admin = User::factory()->admin()->create(['oidc_sub' => 'sub-admin']);
        $moderator = User::factory()->create(['oidc_sub' => 'sub-mod']);
        $moderator->moderator_level = ModeratorLevel::Manage;
        $moderator->save();
        $this->named('taken.name', ['email' => 'taken@example.test']);
        $header = [...PersonRegisterCsv::COLUMNS, 'person_username'];
        $csv = app(PersonRegisterCsv::class);

        $this->actingAs($moderator);
        $denied = $csv->import($this->file($header, [['shoppinglist', '1', '', '', 'new@example.test', 'New Person', 'chosen.name']]), actor: $moderator);
        $this->assertSame([2], array_column($denied->errors, 'line'));
        $this->assertStringContainsString('Only admins set usernames', $denied->errorLines()[0]);
        $this->assertNull(User::query()->where('email', 'new@example.test')->first());

        $this->actingAs($admin);
        $invalid = $csv->import($this->file($header, [
            ['shoppinglist', '1', '', '', 'new@example.test', 'New Person', 'Bad Name'],
            ['shoppinglist', '2', '', '', 'other@example.test', 'Other Person', 'taken.name'],
        ]), actor: $admin);
        $this->assertSame([2, 3], array_column($invalid->errors, 'line'));

        $existing = $csv->import($this->file($header, [['shoppinglist', '1', '', '', 'taken@example.test', '', 'new.name']]), actor: $admin);
        $this->assertStringContainsString('person page', $existing->errorLines()[0]);

        $ok = $csv->import($this->file($header, [['shoppinglist', '1', '', '', 'new@example.test', 'New Person', 'Chosen.Name']]), actor: $admin);
        $this->assertTrue($ok->applied(), implode(' ', $ok->errorLines()));
        $this->assertSame('chosen.name', User::query()->where('email', 'new@example.test')->value('username'));
        $this->assertSame('csv', AuditLog::query()->where('action', AuditAction::UsernameChanged)->latest('id')->first()?->context['source']);
    }

    public function test_the_csv_export_lists_names_and_username(): void
    {
        $person = $this->named('anna.muster', ['first_name' => 'Anna', 'last_name' => 'Muster', 'email' => 'anna@example.test']);
        $this->report('1', 'anna@example.test', 'Anna');

        $csv = app(PersonRegisterCsv::class)->toString(ServiceUser::query()->withMatchedUser()->with(['service', 'matchedUser'])->get());

        $this->assertStringContainsString('person_first_name;person_last_name;person_username', $csv);
        $this->assertStringContainsString('"Anna Muster";Anna;Muster;anna.muster', $csv);
        $this->assertSame('Anna Muster', $person->name);
    }

    public function test_the_backfill_proposes_then_sets_usernames_and_lists_the_rest(): void
    {
        $anna = User::factory()->create(['name' => 'Anna Muster']);
        $three = User::factory()->create(['name' => 'Anna Maria Muster']);
        $kept = $this->named('kept.name', ['name' => 'Kept Person']);
        $taken = User::factory()->create(['name' => 'Carla Beispiel', 'oidc_sub' => 'idp-mine']);
        $twin = User::factory()->create(['name' => 'Anna Muster']);
        $this->idp->users['idp-9'] = new IdentityUser('idp-9', 'x@example.test', 'X', username: 'carla.beispiel');

        $this->backfill()
            ->expectsOutputToContain('Dry run')
            ->expectsOutputToContain('The identity provider is not touched')
            ->expectsOutputToContain('anna.muster')
            ->expectsOutputToContain('1 username(s) proposed, 3 for manual handling.')
            ->assertSuccessful();

        $this->assertNull($anna->fresh()?->username);

        $this->backfill(['--apply' => true])
            ->expectsOutputToContain('1 username(s) set, 3 for manual handling.')
            ->assertSuccessful();

        $anna->refresh();
        $this->assertSame(['Anna', 'Muster', 'anna.muster'], [$anna->first_name, $anna->last_name, $anna->username]);
        $this->assertNull($three->fresh()?->username);
        $this->assertNull($twin->fresh()?->username);
        $this->assertNull($taken->fresh()?->username);
        $this->assertSame('kept.name', $kept->fresh()?->username);
        $this->assertSame('backfill', AuditLog::query()->where('action', AuditAction::UsernameChanged)->latest('id')->first()?->context['source']);
        // Nothing went to the identity provider.
        $this->assertSame([], $this->idp->requestedUsernames);
        $this->assertSame('carla.beispiel', $this->idp->users['idp-9']->username);

        // --dry-run wins over --apply.
        $this->backfill(['--apply' => true, '--dry-run' => true])->expectsOutputToContain('Dry run')->assertSuccessful();
    }

    public function test_the_migration_rolls_back_and_forth(): void
    {
        $this->assertTrue(Schema::hasColumns('users', ['first_name', 'last_name', 'username']));

        // By path, so later migrations do not matter.
        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_26_700000_add_names_and_username_to_users_table.php', '--force' => true]);
        $this->assertFalse(Schema::hasColumn('users', 'username'));
        $this->assertFalse(Schema::hasColumn('users', 'first_name'));

        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(Schema::hasColumns('users', ['first_name', 'last_name', 'username']));
    }
}
