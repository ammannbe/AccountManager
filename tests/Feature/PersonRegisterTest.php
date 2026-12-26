<?php

namespace Tests\Feature;

use App\Accounts\PersonLinkConflict;
use App\Accounts\PersonRegister;
use App\Enums\LinkSource;
use App\Models\Service;
use App\Models\ServiceAccount;
use App\Models\ServiceUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class PersonRegisterTest extends TestCase
{
    use RefreshDatabase;

    private Service $shopping;

    private Service $recipes;

    private PersonRegister $register;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake();
        Mail::fake();
        Notification::fake();
        $this->travelTo(Carbon::parse('2026-12-26 10:00'));
        $this->shopping = Service::factory()->create(['key' => 'shoppinglist', 'name' => 'Shoppinglist']);
        $this->recipes = Service::factory()->create(['key' => 'recipes', 'name' => 'RecipeManager']);
        $this->register = app(PersonRegister::class);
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

    private function personOf(ServiceUser $serviceUser): ?int
    {
        return ServiceUser::query()->withMatchedUser()->findOrFail($serviceUser->id)->matched_user_id;
    }

    private function assertNothingSent(): void
    {
        Notification::assertNothingSent();
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Http::assertNothingSent();
    }

    private function fresh(ServiceUser $serviceUser): ServiceUser
    {
        return ServiceUser::query()->findOrFail($serviceUser->id);
    }

    public function test_import_creates_an_unverified_person_without_identity_or_mail(): void
    {
        $named = $this->report($this->shopping, '1', 'test.person@example.test', 'Test Person');
        $unnamed = $this->report($this->shopping, '2', 'nobody@example.test');

        $result = $this->register->import(collect([$named, $unnamed]));

        $this->assertSame(['created' => 2, 'assigned' => 0, 'skipped' => 0], $result->counts());
        $person = User::query()->where('email', 'test.person@example.test')->firstOrFail();
        $this->assertSame('Test Person', $person->name);
        $this->assertNull($person->email_verified_at);
        $this->assertNull($person->oidc_sub);
        $this->assertNull($person->password);
        $this->assertFalse($person->is_admin);
        $this->assertSame('nobody', User::query()->where('email', 'nobody@example.test')->value('name'));
        $this->assertSame(0, ServiceAccount::query()->count());
        $this->assertSame($person->id, $this->fresh($named)->user_id);
        $this->assertSame(LinkSource::Auto, $this->fresh($named)->link_source);
        $this->assertNothingSent();
    }

    public function test_import_assigns_an_existing_person_instead_of_a_duplicate(): void
    {
        $anna = User::factory()->create(['name' => 'Test Anna', 'email' => 'Anna@Example.test']);
        $serviceUser = $this->report($this->shopping, '1', 'anna@example.test', 'Anna in the app');

        $result = $this->register->import($serviceUser);

        $this->assertSame(['created' => 0, 'assigned' => 1, 'skipped' => 0], $result->counts());
        $this->assertSame(1, User::query()->count());
        $this->assertSame($anna->id, $this->fresh($serviceUser)->user_id);
        $this->assertSame('Test Anna', $anna->fresh()?->name);
    }

    public function test_the_same_email_in_several_services_becomes_one_person(): void
    {
        $shopping = $this->report($this->shopping, '1', 'same@example.test', 'Same Shopping');
        $recipes = $this->report($this->recipes, '7', 'same@example.test', 'Same Recipes');

        $result = $this->register->import(collect([$shopping, $recipes]));

        $this->assertSame(['created' => 1, 'assigned' => 1, 'skipped' => 0], $result->counts());
        $this->assertSame(1, User::query()->count());
        $this->assertSame($this->fresh($shopping)->user_id, $this->fresh($recipes)->user_id);

        // A later import of another service finds the person by the email address.
        $later = $this->report(Service::factory()->create(), '3', 'SAME@example.test');
        $this->assertSame(['created' => 0, 'assigned' => 1, 'skipped' => 0], $this->register->import($later)->counts());
        $this->assertSame(1, User::query()->count());
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        User::factory()->create(['email' => 'known@example.test']);
        $rows = collect([
            $this->report($this->shopping, '1', 'known@example.test'),
            $this->report($this->shopping, '2', 'new@example.test'),
            $this->report($this->recipes, '2', 'new@example.test'),
        ]);

        $result = $this->register->import($rows, dryRun: true);

        $this->assertSame(['created' => 1, 'assigned' => 2, 'skipped' => 0], $result->counts());
        $this->assertSame(1, User::query()->count());
        $this->assertSame(0, ServiceUser::query()->whereNotNull('user_id')->orWhereNotNull('link_source')->count());
        $this->assertNothingSent();
    }

    public function test_import_skips_linked_detached_and_contradicting_users(): void
    {
        $other = User::factory()->create(['email' => 'other@example.test', 'oidc_sub' => 'sub-other']);
        $linked = $this->report($this->shopping, '1', 'linked@example.test');
        $this->register->assign($linked, $other, force: true);
        $detached = $this->report($this->shopping, '2', 'other@example.test');
        $this->register->unlink($detached);
        // Same email as $other, but linked to another identity in the app.
        $contradicting = $this->report($this->recipes, '3', 'other@example.test', null, 'sub-someone-else');

        $result = $this->register->import(collect([$this->fresh($linked), $this->fresh($detached), $contradicting]));

        $this->assertSame(['created' => 0, 'assigned' => 0, 'skipped' => 3], $result->counts());
        $this->assertNull($this->fresh($contradicting)->user_id);
        $this->assertSame(1, User::query()->count());
    }

    public function test_a_manual_link_wins_over_the_computed_match(): void
    {
        $bySub = User::factory()->create(['email' => 'sub@example.test', 'oidc_sub' => 'sub-1']);
        $byEmail = User::factory()->create(['email' => 'mail@example.test']);
        $chosen = User::factory()->create(['email' => 'chosen@example.test']);
        $serviceUser = $this->report($this->shopping, '1', 'mail@example.test', null, 'sub-1');

        // Computed: oidc_sub before email.
        $this->assertSame($bySub->id, $this->personOf($serviceUser));
        $this->assertSame($bySub->id, $serviceUser->linkedUser()?->id);

        $this->register->assign($serviceUser, $chosen, force: true);

        $this->assertSame($chosen->id, $this->personOf($serviceUser));
        $this->assertSame($chosen->id, $this->fresh($serviceUser)->linkedUser()?->id);
        $this->assertSame(LinkSource::Manual, $this->fresh($serviceUser)->link_source);
        $this->assertSame(1, ServiceUser::query()->ofPerson($chosen)->count());
        $this->assertSame(0, ServiceUser::query()->ofPerson($bySub)->count());
        $this->assertSame(0, ServiceUser::query()->ofPerson($byEmail)->count());
    }

    public function test_unlink_leaves_the_user_without_person_until_assigned_again(): void
    {
        $anna = User::factory()->create(['email' => 'anna@example.test']);
        $serviceUser = $this->report($this->shopping, '1', 'anna@example.test');
        $this->assertSame($anna->id, $this->personOf($serviceUser));

        $this->register->unlink($serviceUser);

        $this->assertNull($this->personOf($serviceUser));
        $this->assertNull($this->fresh($serviceUser)->linkedUser());
        $this->assertSame(1, ServiceUser::query()->matched(false)->count());

        $this->register->assign($this->fresh($serviceUser), $anna);
        $this->assertSame($anna->id, $this->personOf($serviceUser));
    }

    public function test_deleting_the_person_falls_back_to_the_computed_match(): void
    {
        $anna = User::factory()->create(['email' => 'anna@example.test']);
        $chosen = User::factory()->create(['email' => 'chosen@example.test']);
        $serviceUser = $this->report($this->shopping, '1', 'anna@example.test');
        $this->register->assign($serviceUser, $chosen, force: true);

        $chosen->delete();

        $this->assertNull($this->fresh($serviceUser)->link_source);
        $this->assertSame($anna->id, $this->personOf($serviceUser));
    }

    public function test_assign_refuses_contradicting_users_unless_forced(): void
    {
        $person = User::factory()->create(['email' => 'person@example.test', 'oidc_sub' => 'sub-person']);
        $owner = User::factory()->create(['name' => 'Test Owner', 'email' => 'owner@example.test']);
        $otherIdentity = $this->report($this->shopping, '1', 'x@example.test', null, 'sub-other');
        $foreignEmail = $this->report($this->shopping, '2', 'owner@example.test');

        foreach ([$otherIdentity, $foreignEmail] as $serviceUser) {
            try {
                $this->register->assign($serviceUser, $person);
                $this->fail('The contradicting user was assigned.');
            } catch (PersonLinkConflict $conflict) {
                $this->assertNotSame([], $conflict->reasons);
            }

            $this->assertNull($this->fresh($serviceUser)->link_source);
        }

        $this->assertStringContainsString('Test Owner', implode(' ', $this->register->conflicts($foreignEmail, $person)));

        $this->register->assign($otherIdentity, $person, force: true);
        $this->assertSame($person->id, $this->fresh($otherIdentity)->user_id);

        // Same identity or an unlinked app account without contradiction is fine.
        $fine = $this->report($this->recipes, '3', 'fine@example.test', null, 'sub-person');
        $this->register->assign($fine, $person);
        $this->assertSame($person->id, $this->fresh($fine)->user_id);
        $this->assertSame([], $this->register->conflicts($this->report($this->recipes, '4', 'new@example.test'), $owner));
    }

    public function test_app_syncs_without_a_known_new_identity_keep_a_stored_link(): void
    {
        // sub-1 belongs to no person, so the stored link stays (ServiceUserIdentityLinkTest covers known identities).
        $secret = $this->shopping->rotateSecret();
        $auth = ['Authorization' => 'Basic '.base64_encode('shoppinglist:'.$secret)];
        $chosen = User::factory()->create(['email' => 'chosen@example.test']);
        $imported = $this->report($this->shopping, '1', 'one@example.test');
        $manual = $this->report($this->shopping, '2', 'two@example.test');
        $detached = $this->report($this->shopping, '3', 'three@example.test');
        $this->register->import($imported);
        $this->register->assign($manual, $chosen);
        $this->register->unlink($detached);
        $importedPerson = $this->fresh($imported)->user_id;

        $this->travel(1)->minute();
        $this->putJson('/api/service-users', ['users' => [
            ['id' => '1', 'email' => 'changed-one@example.test', 'name' => 'Changed', 'oidc_sub' => 'sub-1'],
            ['id' => '2', 'email' => 'two@example.test', 'name' => null],
            ['id' => '3', 'email' => 'three@example.test'],
        ]], $auth)->assertOk();
        $this->postJson('/api/service-users', ['id' => '2', 'email' => 'two-new@example.test', 'name' => 'Two'], $auth)->assertOk();

        $this->assertSame('changed-one@example.test', $this->fresh($imported)->email);
        $this->assertSame($importedPerson, $this->fresh($imported)->user_id);
        $this->assertSame(LinkSource::Auto, $this->fresh($imported)->link_source);
        $this->assertSame('two-new@example.test', $this->fresh($manual)->email);
        $this->assertSame($chosen->id, $this->fresh($manual)->user_id);
        $this->assertSame(LinkSource::Manual, $this->fresh($manual)->link_source);
        $this->assertNull($this->fresh($detached)->user_id);
        $this->assertSame(LinkSource::Manual, $this->fresh($detached)->link_source);

        // A complete sync still removes users the app no longer reports, with their link.
        $this->travel(1)->minute();
        $this->putJson('/api/service-users', ['users' => [['id' => '1', 'email' => 'changed-one@example.test']]], $auth)
            ->assertOk()
            ->assertJson(['upserted' => 1, 'removed' => 2]);
        $this->assertNull($manual->fresh());
        $this->assertSame($importedPerson, $this->fresh($imported)->user_id);
        $this->assertNotNull($chosen->fresh());
    }

    public function test_suggestions_are_only_hints(): void
    {
        $anna = User::factory()->create(['name' => 'Test Änna  Muster', 'email' => 'anna@example.test']);
        $sameName = $this->report($this->shopping, '1', 'other@example.test', 'test anna muster');
        $sameEmail = $this->report($this->shopping, '2', 'anna@example.test', 'Someone');
        $this->register->unlink($sameEmail);
        $unrelated = $this->report($this->shopping, '3', 'nobody@example.test', 'Nobody');
        $matched = $this->report($this->shopping, '4', 'anna@example.test', 'test anna muster');

        $this->assertSame($anna->id, $this->register->suggestion($sameName)['user']->id ?? null);
        $this->assertSame('same name', $this->register->suggestion($sameName)['reason'] ?? null);
        $this->assertSame('same email address', $this->register->suggestion($this->fresh($sameEmail))['reason'] ?? null);
        $this->assertNull($this->register->suggestion($unrelated));
        $this->assertNull($this->register->suggestion($matched));
        $this->assertNull($this->personOf($sameName));
        $this->assertSame(0, ServiceUser::query()->whereNotNull('user_id')->count());
    }
}
