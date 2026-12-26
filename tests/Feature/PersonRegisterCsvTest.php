<?php

namespace Tests\Feature;

use App\Accounts\PersonRegister;
use App\Accounts\PersonRegisterCsv;
use App\Enums\LinkSource;
use App\Models\Service;
use App\Models\ServiceUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\PendingCommand;
use Tests\TestCase;

class PersonRegisterCsvTest extends TestCase
{
    use RefreshDatabase;

    private Service $shopping;

    private Service $recipes;

    private PersonRegisterCsv $csv;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        Notification::fake();
        $this->shopping = Service::factory()->create(['key' => 'shoppinglist', 'name' => 'Shoppinglist']);
        $this->recipes = Service::factory()->create(['key' => 'recipes', 'name' => 'RecipeManager']);
        $this->csv = app(PersonRegisterCsv::class);
    }

    private function report(Service $service, string $id, string $email, ?string $name = null, ?string $sub = null): ServiceUser
    {
        return ServiceUser::query()->create([
            'service_id' => $service->id,
            'external_id' => $id,
            'email' => $email,
            'name' => $name,
            'oidc_sub' => $sub,
            'synced_at' => now(),
        ]);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function file(array $rows, string $delimiter = ';'): string
    {
        $lines = [implode($delimiter, PersonRegisterCsv::COLUMNS)];

        foreach ($rows as $row) {
            $lines[] = implode($delimiter, array_map(fn (string $cell): string => '"'.str_replace('"', '""', $cell).'"', $row));
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function importCsv(array $parameters): PendingCommand
    {
        $command = $this->artisan('service-users:import-csv', $parameters);
        $this->assertInstanceOf(PendingCommand::class, $command);

        return $command;
    }

    private function fresh(ServiceUser $serviceUser): ServiceUser
    {
        return ServiceUser::query()->findOrFail($serviceUser->id);
    }

    public function test_the_export_lists_the_person_and_escapes_formulas(): void
    {
        $anna = User::factory()->create(['name' => 'Test Anna', 'email' => 'anna@example.test']);
        $this->report($this->shopping, '1', 'anna@example.test', '=HYPERLINK("http://evil.test")');
        $this->report($this->recipes, '-2', 'bob@example.test', '@SUM(A1)');
        $this->report($this->recipes, '3', 'carla@example.test', '+Carla');

        $csv = $this->csv->toString(ServiceUser::query()->withMatchedUser()->with(['service', 'matchedUser'])->orderBy('id')->get());
        $lines = explode("\n", trim($csv));

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertSame("\xEF\xBB\xBF".'service;external_id;app_email;app_name;person_email;person_name;person_first_name;person_last_name;person_username', $lines[0]);
        $this->assertSame('shoppinglist;1;anna@example.test;"\'=HYPERLINK(""http://evil.test"")";anna@example.test;"Test Anna";;;', $lines[1]);
        $this->assertSame("recipes;'-2;bob@example.test;'@SUM(A1);;;;;", $lines[2]);
        $this->assertSame("recipes;3;carla@example.test;'+Carla;;;;;", $lines[3]);
        $this->assertSame('Test Anna', $anna->name);
    }

    public function test_the_import_creates_and_assigns_persons_with_manual_links(): void
    {
        $known = User::factory()->create(['name' => 'Test Known', 'email' => 'known@example.test']);
        $named = User::factory()->create(['name' => 'Test Named', 'email' => 'named@example.test']);
        $a = $this->report($this->shopping, '1', 'a@example.test', 'A');
        $b = $this->report($this->recipes, '1', 'b@example.test', 'B');
        $c = $this->report($this->recipes, '2', 'c@example.test', 'C');
        $d = $this->report($this->shopping, '2', 'd@example.test', 'D');
        $e = $this->report($this->shopping, '3', 'known@example.test', 'E');
        $f = $this->report($this->shopping, '4', 'f@example.test', 'F');

        $contents = $this->file([
            ['shoppinglist', '1', 'a@example.test', 'A', 'New@Example.test', 'Test New'],
            ['recipes', '1', 'b@example.test', 'B', 'new@example.test', 'Other name'],
            ['recipes', '2', 'c@example.test', 'C', 'KNOWN@example.test', ''],
            ['shoppinglist', '2', 'd@example.test', 'D', '', ''],
            ['shoppinglist', '3', 'known@example.test', 'E', 'known@example.test', 'Test Known'],
            ['shoppinglist', '4', 'f@example.test', 'F', '', 'test  named'],
        ]);

        $dry = $this->csv->import($contents, dryRun: true);
        $this->assertSame([], $dry->errors);
        $this->assertSame([1, 4, 2], [$dry->created, $dry->assigned, $dry->unchanged]);
        $this->assertSame(2, User::query()->count());
        $this->assertSame(0, ServiceUser::query()->whereNotNull('link_source')->count());

        $result = $this->csv->import($contents);

        $this->assertTrue($result->applied());
        $new = User::query()->where('email', 'new@example.test')->firstOrFail();
        $this->assertSame('Test New', $new->name);
        $this->assertNull($new->email_verified_at);
        $this->assertSame($new->id, $this->fresh($a)->user_id);
        $this->assertSame($new->id, $this->fresh($b)->user_id);
        $this->assertSame($known->id, $this->fresh($c)->user_id);
        $this->assertSame($named->id, $this->fresh($f)->user_id);
        $this->assertSame(LinkSource::Manual, $this->fresh($a)->link_source);
        $this->assertNull($this->fresh($d)->link_source);
        // Already the computed person: nothing stored.
        $this->assertNull($this->fresh($e)->link_source);
        $this->assertSame(3, User::query()->count());
        Mail::assertNothingSent();
        Notification::assertNothingSent();
    }

    public function test_the_import_validates_strictly_and_changes_nothing_on_errors(): void
    {
        $person = User::factory()->create(['email' => 'person@example.test', 'oidc_sub' => 'sub-person']);
        User::factory()->count(2)->create(['name' => 'Test Twin']);
        $this->report($this->shopping, '1', 'a@example.test');
        $this->report($this->shopping, '2', 'b@example.test', null, 'sub-other');

        $result = $this->csv->import($this->file([
            ['shoppinglist', '1', '', '', 'valid@example.test', 'Test Valid'],
            ['unknown', '1', '', '', 'x@example.test', ''],
            ['shoppinglist', '99', '', '', 'x@example.test', ''],
            ['shoppinglist', '1', '', '', 'again@example.test', ''],
            ['shoppinglist', '2', '', '', 'person@example.test', ''],
            ['recipes', '1', '', '', 'x@example.test', ''],
        ])."shoppinglist;1;too;few\n");

        $this->assertFalse($result->applied());
        $lines = array_column($result->errors, 'line');
        $this->assertSame([3, 4, 5, 6, 7, 8], $lines);
        $this->assertStringStartsWith('Line 3: ', $result->errorLines()[0]);
        $this->assertSame(3, User::query()->count());
        $this->assertSame(0, ServiceUser::query()->whereNotNull('link_source')->count());
        $this->assertNotNull($person->fresh());

        $invalid = $this->csv->import($this->file([['shoppinglist', '1', '', '', 'not-an-email', '']]));
        $this->assertSame([2], array_column($invalid->errors, 'line'));

        $nameOnly = $this->csv->import($this->file([['shoppinglist', '1', '', '', '', 'Test Twin'], ['shoppinglist', '2', '', '', '', 'Nobody Known']]));
        $this->assertSame([2, 3], array_column($nameOnly->errors, 'line'));

        $control = $this->csv->import($this->file([['shoppinglist', '1', '', '', 'ok@example.test', "Bad\x07Name"]]));
        $this->assertSame([2], array_column($control->errors, 'line'));

        $this->assertSame([1], array_column($this->csv->import("service;external_id\nshoppinglist;1\n")->errors, 'line'));
        $this->assertSame([1], array_column($this->csv->import('')->errors, 'line'));
        $this->assertSame([0], array_column($this->csv->import("\xFF\xFE")->errors, 'line'));
        $this->assertSame(0, ServiceUser::query()->whereNotNull('link_source')->count());
    }

    public function test_the_import_reads_its_own_export_with_escaped_cells_and_commas(): void
    {
        $this->report($this->shopping, '-5', 'minus@example.test', '-Minus');
        $export = $this->csv->toString(ServiceUser::query()->withMatchedUser()->with(['service', 'matchedUser'])->get());

        $edited = str_replace("'-Minus;;", "'-Minus;minus@example.test;'-Minus", $export);
        $result = $this->csv->import($edited);

        $this->assertTrue($result->applied(), implode(' ', $result->errorLines()));
        $this->assertSame('-Minus', User::query()->where('email', 'minus@example.test')->value('name'));

        $comma = $this->csv->import(implode(',', PersonRegisterCsv::COLUMNS)."\nshoppinglist,-5,,,minus@example.test,\n");
        $this->assertSame([], $comma->errors);
        $this->assertSame(1, $comma->unchanged);
    }

    public function test_the_command_checks_and_imports_a_file(): void
    {
        $serviceUser = $this->report($this->shopping, '1', 'a@example.test');
        $path = tempnam(sys_get_temp_dir(), 'csv');
        $this->assertIsString($path);
        file_put_contents($path, $this->file([['shoppinglist', '1', '', '', 'cli@example.test', 'Test Cli']]));

        $this->importCsv(['file' => $path, '--dry-run' => true])
            ->expectsOutputToContain('Check only: 1 new persons, 1 lines to assign, 0 unchanged.')
            ->assertSuccessful();
        $this->assertNull($this->fresh($serviceUser)->user_id);

        $this->importCsv(['file' => $path])->assertSuccessful();
        $this->assertSame(User::query()->where('email', 'cli@example.test')->value('id'), $this->fresh($serviceUser)->user_id);

        file_put_contents($path, $this->file([['nope', '1', '', '', 'x@example.test', '']]));
        $this->importCsv(['file' => $path])
            ->expectsOutputToContain('Line 2: ')
            ->assertFailed();

        $this->importCsv(['file' => $path.'-missing'])->assertFailed();
        unlink($path);
    }

    public function test_the_register_and_csv_share_the_name_normalization(): void
    {
        $this->assertSame('test anna muster', PersonRegister::normalizeName("  Test   Änna\tMuster "));
        $this->assertSame("'=1", PersonRegisterCsv::cell('=1'));
        $this->assertSame('=1', PersonRegisterCsv::uncell("'=1"));
        $this->assertSame("'quoted", PersonRegisterCsv::uncell("'quoted"));
    }
}
