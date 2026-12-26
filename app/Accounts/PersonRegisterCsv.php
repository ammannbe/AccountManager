<?php

namespace App\Accounts;

use App\Audit\Audit;
use App\Auth\Permissions;
use App\Enums\AuditAction;
use App\Enums\LinkSource;
use App\Models\Service;
use App\Models\ServiceUser;
use App\Models\User;
use App\Rules\UsernameRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * CSV review of the person register: export the reported users with their person, edit the person
 * columns in a spreadsheet, import the file again. The import never trusts the file: strict header,
 * known service and external id per line, valid addresses, all lines checked before anything changes
 * (one error = nothing applied). Only `service`, `external_id`, `person_email` and `person_name` are
 * read, for new persons also the optional `person_first_name`, `person_last_name` and (admins and the
 * console only) `person_username`; empty person columns leave the line unchanged. Without a username
 * a new person gets the generated one when it is free (otherwise none, listed in the notes).
 */
class PersonRegisterCsv
{
    public const COLUMNS = ['service', 'external_id', 'app_email', 'app_name', 'person_email', 'person_name'];

    /** Optional on import (older files work), always exported. */
    public const OPTIONAL_COLUMNS = ['person_first_name', 'person_last_name', 'person_username'];

    public const MAX_LINES = 10000;

    public const MAX_BYTES = 2 * 1024 * 1024;

    private const DELIMITER = ';';

    public function __construct(private readonly PersonRegister $register) {}

    /**
     * Writes the CSV (UTF-8 with BOM for spreadsheets, semicolons) to a stream.
     *
     * @param  resource  $stream
     * @param  iterable<ServiceUser>  $serviceUsers  with the scope withMatchedUser() and service loaded
     */
    public function export($stream, iterable $serviceUsers): void
    {
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, [...self::COLUMNS, ...self::OPTIONAL_COLUMNS], self::DELIMITER, escape: '');

        foreach ($serviceUsers as $serviceUser) {
            $person = $serviceUser->linkedUser();

            fputcsv($stream, array_map(self::cell(...), [
                $serviceUser->service->key,
                $serviceUser->external_id,
                $serviceUser->email,
                $serviceUser->name,
                $person?->email,
                $person?->name,
                $person?->first_name,
                $person?->last_name,
                $person?->username,
            ]), self::DELIMITER, escape: '');
        }
    }

    /**
     * @param  iterable<ServiceUser>  $serviceUsers
     */
    public function toString(iterable $serviceUsers): string
    {
        $stream = self::temp();
        $this->export($stream, $serviceUsers);
        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /**
     * A cell that cannot start a formula in a spreadsheet: values starting with = + - @ (or a tab or
     * carriage return) get a leading apostrophe.
     */
    public static function cell(?string $value): string
    {
        $value = (string) $value;

        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }

    /**
     * Reverses cell() for the columns read from an imported file.
     */
    public static function uncell(string $value): string
    {
        return strlen($value) > 1 && $value[0] === "'" && in_array($value[1], ['=', '+', '-', '@', "\t", "\r"], true)
            ? substr($value, 1)
            : $value;
    }

    /**
     * Checks the file and, without errors and dry run, creates or assigns the persons (manual links).
     * With a moderator as actor, lines that move a user from or to a person the moderator does not
     * manage are errors (App\Auth\Permissions::canManage()); the console passes no actor.
     */
    public function import(string $contents, bool $dryRun = false, ?User $actor = null): CsvImportResult
    {
        $result = new CsvImportResult($dryRun);

        if (strlen($contents) > self::MAX_BYTES) {
            return $result->fail(0, __('The file is larger than :size MB.', ['size' => self::MAX_BYTES / 1024 / 1024]));
        }

        if (! mb_check_encoding($contents, 'UTF-8')) {
            return $result->fail(0, __('The file must be UTF-8 encoded.'));
        }

        $rows = $this->rows(str_starts_with($contents, "\xEF\xBB\xBF") ? substr($contents, 3) : $contents);

        if ($rows === []) {
            return $result->fail(1, __('The file is empty.'));
        }

        $header = array_map(fn (?string $value): string => mb_strtolower(trim((string) $value)), $rows[0][1]);
        $missing = array_diff(self::COLUMNS, $header);

        if ($missing !== [] || count($header) !== count(array_unique($header))) {
            return $result->fail(1, __('The header must contain the columns :columns once each.', ['columns' => implode(', ', self::COLUMNS)]));
        }

        if (count($rows) - 1 > self::MAX_LINES) {
            return $result->fail(0, __('At most :count lines per file.', ['count' => self::MAX_LINES]));
        }

        $index = array_flip($header);
        $services = Service::query()->pluck('id', 'key');
        /** @var array<string, true> $seen */
        $seen = [];
        /** @var list<array{service_user: ServiceUser, user: User|null, email: string|null, name: string|null}> $plan */
        $plan = [];
        /** @var array<string, array{line: int, name: string|null, first: string|null, last: string|null, username: string|null}> $newPersons by email */
        $newPersons = [];
        $optional = fn (array $row, string $column): string => isset($index[$column]) ? self::uncell(trim((string) $row[$index[$column]])) : '';

        foreach (array_slice($rows, 1) as [$line, $row]) {
            if ($row === [null] || $row === ['']) {
                continue;
            }

            if (count($row) !== count($header)) {
                $result->error($line, __('Expected :expected columns, found :found.', ['expected' => count($header), 'found' => count($row)]));

                continue;
            }

            $value = fn (string $column): string => self::uncell(trim((string) $row[$index[$column]]));
            $serviceKey = $value('service');
            $externalId = $value('external_id');
            $email = mb_strtolower($value('person_email'));
            $name = $value('person_name');

            if (! $services->has($serviceKey)) {
                $result->error($line, __('Unknown service «:key».', ['key' => mb_substr($serviceKey, 0, 50)]));

                continue;
            }

            if (isset($seen[$serviceKey."\0".$externalId])) {
                $result->error($line, __('The user :id of :service appears more than once.', ['id' => mb_substr($externalId, 0, 100), 'service' => $serviceKey]));

                continue;
            }

            $seen[$serviceKey."\0".$externalId] = true;

            /** @var ServiceUser|null $serviceUser */
            $serviceUser = ServiceUser::query()->withMatchedUser()
                ->where('service_id', $services[$serviceKey])
                ->where('external_id', $externalId)
                ->first();

            if ($serviceUser === null) {
                $result->error($line, __('The service :service has not reported a user :id.', ['service' => $serviceKey, 'id' => mb_substr($externalId, 0, 100)]));

                continue;
            }

            $firstName = $optional($row, 'person_first_name');
            $lastName = $optional($row, 'person_last_name');
            $username = UsernameRules::normalize($optional($row, 'person_username'));

            $validator = Validator::make(['email' => $email, 'name' => $name, 'first_name' => $firstName, 'last_name' => $lastName], [
                'email' => ['nullable', 'string', 'email', 'max:255'],
                'name' => ['nullable', 'string', 'max:255', 'regex:/^[^\p{Cc}]*$/u'],
                'first_name' => ['nullable', 'string', 'max:100', 'regex:/^[^\p{Cc}]*$/u'],
                'last_name' => ['nullable', 'string', 'max:100', 'regex:/^[^\p{Cc}]*$/u'],
            ]);

            if ($validator->fails()) {
                $result->error($line, implode(' ', $validator->errors()->all()));

                continue;
            }

            // Only admins (and the console) set usernames; moderators get the generated one.
            if ($username !== '' && $actor !== null && ! $actor->is_admin) {
                $result->error($line, __('Only admins set usernames: leave person_username empty.'));

                continue;
            }

            if ($username !== '' && ($problem = UsernameRules::problem($username)) !== null) {
                $result->error($line, $problem);

                continue;
            }

            if ($email === '' && $name === '') {
                $result->unchanged++;

                continue;
            }

            if ($email === '') {
                $named = $this->register->usersNamed($name);

                if (count($named) !== 1) {
                    $result->error($line, $named === []
                        ? __('No person named «:name»; give the email address or create the person first (also without an address).', ['name' => mb_substr($name, 0, 100)])
                        : __('More than one person is named «:name»; give the email address.', ['name' => mb_substr($name, 0, 100)]));

                    continue;
                }

                $user = $named[0];
            } else {
                $user = User::query()->whereRaw('lower(email) = ?', [$email])->first();
            }

            if ($actor !== null && ! $actor->is_admin && ! $this->mayChange($actor, $serviceUser, $user)) {
                $result->error($line, __('You may not change the links of this person.'));

                continue;
            }

            if (($conflicts = $this->register->conflicts($serviceUser, $user)) !== []) {
                $result->error($line, implode(' ', $conflicts));

                continue;
            }

            // Usernames of existing persons change on the person page (the identity provider follows there).
            if ($user !== null && $username !== '' && $username !== $user->username) {
                $result->error($line, __('The username of an existing person is changed on the person page.'));

                continue;
            }

            if ($user !== null && $serviceUser->matched_user_id === $user->getKey()) {
                $result->unchanged++;

                continue;
            }

            if ($user === null) {
                $newPersons[$email] ??= [
                    'line' => $line,
                    'name' => $name !== '' ? $name : null,
                    'first' => $firstName !== '' ? $firstName : null,
                    'last' => $lastName !== '' ? $lastName : null,
                    'username' => $username !== '' ? $username : null,
                ];
            }

            $plan[] = ['service_user' => $serviceUser, 'user' => $user, 'email' => $email === '' ? null : $email, 'name' => $name];
        }

        $newPersons = $this->usernames($newPersons, $result);

        $result->created = count($newPersons);
        $result->assigned = count($plan);

        if ($result->errors !== [] || $dryRun) {
            return $result;
        }

        DB::transaction(function () use ($plan, $newPersons): void {
            $created = [];

            foreach ($newPersons as $email => $person) {
                $created[$email] = $this->register->createPerson(
                    $person['name'] ?? ($person['first'] !== null && $person['last'] !== null ? $person['first'].' '.$person['last'] : null),
                    $email,
                    $person['first'],
                    $person['last'],
                    $person['username'],
                    'csv',
                );
            }

            foreach ($plan as $item) {
                $user = $item['user'] ?? $created[(string) $item['email']];
                $this->register->store($item['service_user'], $user, LinkSource::Manual);
            }
        });

        app(Audit::class)->record(AuditAction::PersonsCsvImported, null, ['created' => $result->created, 'assigned' => $result->assigned, 'unchanged' => $result->unchanged]);

        return $result;
    }

    /**
     * Usernames of the new persons: a given one must be free and unique in the file (error), otherwise
     * the generated one from first and last name (or a name of exactly two tokens) when it is free;
     * a taken or unusable one leaves the person without (note, an admin sets it).
     *
     * @param  array<string, array{line: int, name: string|null, first: string|null, last: string|null, username: string|null}>  $newPersons
     * @return array<string, array{line: int, name: string|null, first: string|null, last: string|null, username: string|null}>
     */
    private function usernames(array $newPersons, CsvImportResult $result): array
    {
        $generator = app(UsernameGenerator::class);
        /** @var array<string, true> $planned */
        $planned = [];

        foreach ($newPersons as $email => $person) {
            if ($person['username'] !== null) {
                $taken = isset($planned[$person['username']])
                    ? (string) __('The username :username appears more than once.', ['username' => $person['username']])
                    : $generator->taken($person['username']);

                if ($taken !== null) {
                    $result->error($person['line'], $taken);
                }

                $planned[$person['username']] = true;

                continue;
            }

            if ($person['first'] === null || $person['last'] === null) {
                [$first, $last] = UsernameGenerator::split($person['name']) ?? [$person['first'], $person['last']];
                $person['first'] ??= $first;
                $person['last'] ??= $last;
            }

            $names = $person['first'] !== null && $person['last'] !== null ? [$person['first'], $person['last']] : null;
            $suggestion = $this->register->proposeUsername($names, $planned);

            if ($suggestion->available()) {
                $person['username'] = $suggestion->username;
                $planned[(string) $suggestion->username] = true;
            } else {
                $result->note($person['line'], __('New person without username: :message', ['message' => $suggestion->message]));
            }

            $newPersons[$email] = $person;
        }

        return $newPersons;
    }

    private function mayChange(User $actor, ServiceUser $serviceUser, ?User $target): bool
    {
        $current = $this->register->person($serviceUser);

        return ($current === null || Permissions::canManage($actor, $current))
            && ($target === null || Permissions::canManage($actor, $target));
    }

    /**
     * @return resource
     */
    private static function temp()
    {
        $stream = fopen('php://temp', 'r+');

        if ($stream === false) {
            throw new RuntimeException('Cannot open a temporary stream.');
        }

        return $stream;
    }

    /**
     * Parsed records with their line number (header = 1); the delimiter (; or ,) follows the header.
     *
     * @return list<array{0: int, 1: list<string|null>}>
     */
    private function rows(string $contents): array
    {
        $firstLine = strtok($contents, "\r\n") ?: '';
        $delimiter = substr_count($firstLine, ',') > substr_count($firstLine, ';') ? ',' : ';';

        $stream = self::temp();
        fwrite($stream, $contents);
        rewind($stream);

        $rows = [];
        $line = 1;

        while (($row = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
            $rows[] = [$line, $row];
            $line++;
        }

        fclose($stream);

        return $rows;
    }
}
