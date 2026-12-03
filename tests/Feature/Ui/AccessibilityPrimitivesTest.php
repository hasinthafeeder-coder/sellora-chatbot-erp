<?php

namespace Tests\Feature\Ui;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * Task 23a — Shared accessibility primitives (markup / association contracts).
 *
 * Keyboard focus trapping and restoration for dialog + mobile drawer require a
 * real browser (Alpine runtime). Those behaviors are not asserted here.
 */
class AccessibilityPrimitivesTest extends TestCase
{
    use RefreshDatabase;

    public function test_form_field_associates_error_via_aria_describedby(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-forms.form-field label="Name" htmlFor="name" :error="$error">
                <x-forms.input id="name" name="name" :invalid="true" />
            </x-forms.form-field>
        BLADE, ['error' => 'The name field is required.']);

        $this->assertStringContainsString('id="name-error"', $html);
        $this->assertStringContainsString('role="alert"', $html);
        $this->assertStringContainsString('aria-describedby="name-error"', $html);
        $this->assertStringContainsString('for="name"', $html);
        $this->assertStringContainsString('id="name"', $html);
    }

    public function test_form_field_associates_helper_via_aria_describedby(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-forms.form-field label="Slug" htmlFor="slug" helper-text="Permanent identifier.">
                <x-forms.input id="slug" name="slug" />
            </x-forms.form-field>
        BLADE);

        $this->assertStringContainsString('id="slug-helper"', $html);
        $this->assertStringContainsString('aria-describedby="slug-helper"', $html);
        $this->assertStringNotContainsString('role="alert"', $html);
    }

    public function test_form_control_merges_caller_aria_describedby_with_error(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-forms.form-field label="Name" htmlFor="name" :error="$error">
                <x-forms.input id="name" name="name" aria-describedby="name-extra" :invalid="true" />
            </x-forms.form-field>
        BLADE, ['error' => 'Required.']);

        $this->assertMatchesRegularExpression(
            '/aria-describedby="[^"]*\bname-extra\b[^"]*\bname-error\b[^"]*"|aria-describedby="[^"]*\bname-error\b[^"]*\bname-extra\b[^"]*"/',
            $html,
        );
    }

    public function test_form_control_does_not_overwrite_caller_id(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-forms.form-field label="Name" htmlFor="name">
                <x-forms.input id="custom-name" name="name" />
            </x-forms.form-field>
        BLADE);

        $this->assertStringContainsString('id="custom-name"', $html);
        $this->assertStringContainsString('for="name"', $html);
    }

    public function test_dialog_markup_exposes_accessible_name_and_focus_hooks(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-ui.dialog title="Archive item" description="This cannot be undone." name="archive">
                <x-slot:trigger>
                    <button type="button">Archive</button>
                </x-slot:trigger>
                <p>Dialog body</p>
            </x-ui.dialog>
        BLADE);

        $this->assertStringContainsString('role="dialog"', $html);
        $this->assertStringContainsString('aria-modal="true"', $html);
        $this->assertStringContainsString('aria-labelledby="archive-title"', $html);
        $this->assertStringContainsString('aria-describedby="archive-description"', $html);
        $this->assertStringContainsString('id="archive-title"', $html);
        $this->assertStringContainsString('id="archive-description"', $html);
        $this->assertStringContainsString('x-ref="dialogRoot"', $html);
        $this->assertStringContainsString('x-ref="dialogPanel"', $html);
        $this->assertStringContainsString('onWindowKeydown($event)', $html);
        $this->assertStringContainsString('x-data="dialog()"', $html);
        $this->assertStringContainsString('sellora-dialog-open.window', $html);
        $this->assertStringContainsString('sellora-dialog-close.window', $html);
    }

    public function test_workspace_shell_exposes_mobile_menu_trigger_ref(): void
    {
        [$user, $business] = $this->memberWithBusiness();

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('x-ref="mobileMenuTrigger"', false)
            ->assertSee('x-ref="mobileDrawer"', false)
            ->assertSee('aria-label="Open navigation"', false)
            ->assertSee('[x-cloak]{display:none!important}', false);
    }

    public function test_guest_and_platform_admin_layouts_include_x_cloak_rule(): void
    {
        $this->get(route('sign-in'))
            ->assertOk()
            ->assertSee('[x-cloak]{display:none!important}', false);

        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)
            ->get(route('admin.landing'))
            ->assertOk()
            ->assertSee('[x-cloak]{display:none!important}', false)
            ->assertSee('Sellora System Administration', false);
    }

    public function test_settings_validation_error_associates_field_in_http_response(): void
    {
        [$user, $business] = $this->memberWithBusiness('A11y Settings Co', 'a11y-settings-co');

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->from(route('settings'))
            ->followingRedirects()
            ->put(route('settings.update'), ['name' => ''])
            ->assertOk()
            ->assertSee('id="name-error"', false)
            ->assertSee('aria-describedby="name-error"', false)
            ->assertSee('role="alert"', false);
    }

    public function test_sign_in_validation_associates_field_errors(): void
    {
        $html = $this->from(route('sign-in'))
            ->followingRedirects()
            ->post(route('sign-in.store'), [
                'email' => 'not-an-email',
                'password' => 'secret',
            ])
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('id="email-error"', $html);
        $this->assertStringContainsString('aria-describedby="email-error"', $html);
        $this->assertStringContainsString('role="alert"', $html);
    }

    public function test_confirm_action_cancel_control_does_not_submit(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-ui.confirm-action
                name="cancel-demo"
                title="Cancel demo?"
                action="/demo/cancel"
                confirm-label="Confirm"
            >
                <x-slot:trigger>
                    <button type="button">Open</button>
                </x-slot:trigger>
                Body
            </x-ui.confirm-action>
        BLADE);

        $this->assertStringContainsString('aria-label="Close dialog"', $html);
        $this->assertStringContainsString('x-on:click="hide()"', $html);
        $this->assertStringContainsString('Cancel', $html);
        $this->assertStringContainsString('method="post"', $html);
        $this->assertStringContainsString('type="submit"', $html);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(
        string $name = 'A11y Shell Co',
        string $slug = 'a11y-shell-co',
    ): array {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        return [$user, $business];
    }
}
