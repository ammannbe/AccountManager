<?php

namespace Tests\Feature;

use App\Models\Household;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Layout of the portal in the look of Chorelist and Shoppinglist: app bar, floating tab bar, toast and the
 * confirmation dialog (logged in), the centred column (guests).
 */
class PortalLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_portal_page_renders_with_the_tab_bar(): void
    {
        $user = User::factory()->create();

        foreach (['portal', 'households.index', 'invoices.index', 'profile'] as $route) {
            $this->actingAs($user)->get(route($route))
                ->assertOk()
                ->assertSee('viewport-fit=cover', false)
                ->assertSee('class="has-tab-bar', false)
                ->assertSee('data-tab-bar', false)
                ->assertSee('data-confirm-dialog', false);
        }
    }

    public function test_the_tab_bar_marks_the_current_section(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('households.index'))
            ->assertSeeInOrder([route('portal'), route('households.index'), 'aria-current="page"', route('profile')], false);
    }

    public function test_the_invoices_tab_follows_the_billing_switch(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('portal'))->assertDontSee(route('invoices.index'), false);

        Invoice::factory()->create(['user_id' => $user->id]);
        $this->actingAs($user)->get(route('portal'))->assertSee(route('invoices.index'), false);

        config(['billing.enabled' => false]);

        $this->actingAs($user)->get(route('portal'))
            ->assertSee(route('households.index'), false)
            ->assertDontSee(route('invoices.index'), false);
    }

    public function test_only_users_with_panel_access_get_the_admin_link(): void
    {
        $user = User::factory()->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($user)->get(route('portal'))->assertDontSee('/admin"', false);
        $this->actingAs($admin)->get(route('portal'))->assertSee('/admin"', false);
    }

    public function test_a_status_message_is_a_toast_for_logged_in_users(): void
    {
        $this->actingAs(User::factory()->create())->withSession(['status' => 'Saved for the test.'])->get(route('profile'))
            ->assertSee('data-toast', false)
            ->assertSee('Saved for the test.');
    }

    public function test_guests_get_the_centred_column_without_the_tab_bar(): void
    {
        $this->withSession(['status' => 'Shown inline.'])->get(route('login'))
            ->assertOk()
            ->assertSee('Shown inline.')
            ->assertDontSee('data-toast', false)
            ->assertDontSee('data-tab-bar', false)
            ->assertDontSee('data-confirm-dialog', false);
    }

    public function test_destructive_household_actions_ask_in_the_dialog(): void
    {
        $user = User::factory()->create();
        $household = Household::factory()->create(['name' => 'Testhaus']);
        $household->users()->attach($user->id, ['role' => 'admin']);

        $this->actingAs($user)->get(route('households.index'))
            ->assertOk()
            ->assertSee('data-confirm="Leave the household?', false)
            ->assertSee('data-confirm="Delete the household?', false)
            ->assertDontSee('onsubmit=', false);
    }
}
