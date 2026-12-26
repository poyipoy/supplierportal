<?php

namespace Tests\Feature;

use App\Models\User;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserAccountNavigationTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_menu_has_the_account_actions_in_order_and_preserves_post_logout(): void
    {
        $user = User::factory()->create(['role' => 'admin']);
        $response = $this->actingAs($user)->get(route('profile.edit'))->assertOk();
        $xpath = $this->xpath($response->getContent());
        $trigger = $xpath->query('//button[contains(@class, "topbar-user-trigger") and .//span[contains(@class, "tw:sr-only") and normalize-space(.)="Open user menu"]]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $trigger);
        $this->assertTrue($trigger->hasAttribute('data-ui-dropdown-trigger'));
        $this->assertSame('true', $trigger->getAttribute('data-ui-popover-disclosure'));
        $this->assertFalse($trigger->hasAttribute('aria-haspopup'));
        $this->assertFalse($trigger->hasAttribute('title'));
        $this->assertSame('topbarUserMenuPopover', $trigger->getAttribute('popovertarget'));
        $this->assertSame('false', $trigger->getAttribute('aria-expanded'));

        $menu = $xpath->query('//button[contains(@class, "topbar-user-trigger")]/following-sibling::ul[@id="topbarUserMenuPopover"][@popover="auto"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $menu);
        $actions = $xpath->query(
            './/a[not(ancestor::*[@data-locale-switcher]) and not(@data-portal-switch-link)] | .//button[@type="submit" and not(ancestor::*[@data-locale-switcher]) and not(ancestor::*[@data-quick-theme-form]) and not(ancestor::*[@data-portal-switch-form])]',
            $menu
        );
        $labels = [];
        foreach ($actions as $action) {
            $labels[] = preg_replace('/\s+/', ' ', trim($action->textContent));
        }
        $this->assertSame(['My Profile', 'Security', 'Notification Settings', 'Customization', 'Sign out'], $labels);
        $themeButtons = $xpath->query('.//form[@data-quick-theme-form]//button[@type="submit"][@data-theme-option]', $menu);
        $this->assertCount(3, $themeButtons);
        $this->assertSame(route('profile.edit'), $actions->item(0)->getAttribute('href'));
        $this->assertSame('page', $actions->item(0)->getAttribute('aria-current'));
        $this->assertFalse($actions->item(1)->hasAttribute('aria-current'));
        $this->assertSame(route('profile.security'), $actions->item(1)->getAttribute('href'));
        $this->assertSame('true', $actions->item(1)->getAttribute('data-account-top-level'));
        $this->assertSame(__('navigation.account_nav.opens_full_page'), $actions->item(1)->getAttribute('data-ui-tooltip'));
        $this->assertSame(route('profile.notifications'), $actions->item(2)->getAttribute('href'));
        $this->assertSame(route('profile.customization'), $actions->item(3)->getAttribute('href'));
        $this->assertStringContainsString($user->email, $menu->textContent);
        $this->assertStringContainsString('ui-user-menu', $menu->getAttribute('class'));
        $header = $xpath->query('.//li[contains(@class, "ui-user-menu__header")]', $menu)->item(0);
        $this->assertInstanceOf(DOMElement::class, $header);
        $this->assertStringContainsString($user->name, $header->textContent);
        $this->assertStringContainsString($user->email, $header->textContent);
        $this->assertStringContainsString(__('navigation.roles.admin'), $header->textContent);
        $this->assertCount(1, $xpath->query('.//*[contains(@class, "ui-user-menu__name") and @data-ui-tooltip-when="overflow"]', $header));
        $this->assertCount(1, $xpath->query('.//*[contains(@class, "ui-user-menu__email") and @data-ui-tooltip-when="overflow"]', $header));
        $this->assertCount(2, $xpath->query('.//hr', $menu));
        $logout = $xpath->query('.//form[@data-logout-form]', $menu)->item(0);
        $this->assertSame('POST', $logout->getAttribute('method'));
        $this->assertSame(route('logout'), $logout->getAttribute('action'));
        $this->assertCount(1, $xpath->query('.//input[@name="_token"]', $logout));
        $this->assertCount(0, $xpath->query('.//*[@role="menu"]', $menu));
    }

    public function test_user_menu_shows_supplier_scope_and_password_attention_indicator(): void
    {
        $supplier = User::factory()->create([
            'role' => 'supplier',
            'must_change_password' => true,
        ]);
        $supplier->supplierScopes()->firstOrCreate(['scope' => 'import']);

        $response = $this->actingAs($supplier)
            ->withSession(['supplier_context' => 'import'])
            ->get(route('profile.security'))
            ->assertOk();

        $xpath = $this->xpath($response->getContent());
        $menu = $xpath->query('//ul[@id="topbarUserMenuPopover"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $menu);
        $header = $xpath->query('.//li[contains(@class, "ui-user-menu__header")]', $menu)->item(0);
        $this->assertInstanceOf(DOMElement::class, $header);
        $this->assertStringContainsString('Material Procurement', $header->textContent);

        $securityLink = $xpath->query('.//a[@href="'.route('profile.security').'"]', $menu)->item(0);
        $this->assertInstanceOf(DOMElement::class, $securityLink);
        $this->assertSame('page', $securityLink->getAttribute('aria-current'));
        $this->assertStringContainsString('Action required', $securityLink->textContent);
    }

    public function test_security_destination_has_a_dedicated_heading_and_no_obsolete_fragment(): void
    {
        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('profile.security'))->assertOk();
        $heading = $this->xpath($response->getContent())->query('//h1')->item(0);
        $this->assertInstanceOf(DOMElement::class, $heading);
        $this->assertSame('Security', trim($heading->textContent));
        $response->assertDontSee('profile-security-title', false);
    }

    public function test_quick_theme_endpoint_persists_theme_for_current_user_only_and_rejects_invalid_values(): void
    {
        $this->patchJson(route('profile.theme.update'), ['theme' => 'dark'])
            ->assertUnauthorized();

        $user = User::factory()->create(['role' => 'purchasing']);
        $other = User::factory()->create(['role' => 'purchasing']);
        $user->preference()->create([
            'theme' => 'light',
            'density' => 'compact',
            'sidebar_state' => 'collapsed',
            'page_size' => 50,
            'quick_access' => [],
        ]);
        $other->preference()->create([
            'theme' => 'light',
            'density' => 'comfortable',
            'sidebar_state' => 'expanded',
            'page_size' => 25,
            'quick_access' => [],
        ]);

        $this->actingAs($user)
            ->patchJson(route('profile.theme.update'), ['theme' => 'dark'])
            ->assertOk()
            ->assertJson(['ok' => true, 'theme' => 'dark']);

        $fresh = $user->preference()->firstOrFail();
        $this->assertSame('dark', $fresh->theme);
        $this->assertSame('compact', $fresh->density);
        $this->assertSame('collapsed', $fresh->sidebar_state);
        $this->assertSame(50, $fresh->page_size);
        $this->assertSame('light', $other->preference()->firstOrFail()->theme);

        // Non-AJAX fallback redirects back cleanly
        $this->actingAs($user)
            ->from(route('profile.edit'))
            ->patch(route('profile.theme.update'), ['theme' => 'system'])
            ->assertRedirect(route('profile.edit'));
        $this->assertSame('system', $user->preference()->firstOrFail()->theme);

        // Invalid theme rejected with 422 without changing stored value
        $this->actingAs($user)
            ->patchJson(route('profile.theme.update'), ['theme' => 'neon-green'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['theme']);
        $this->assertSame('system', $user->preference()->firstOrFail()->theme);
    }

    public function test_dual_scope_supplier_sees_portal_switch_action_while_single_scope_and_internal_users_do_not(): void
    {
        $dualSupplier = User::factory()->create(['role' => 'supplier']);
        $dualSupplier->supplierScopes()->firstOrCreate(['scope' => 'import']);
        $dualSupplier->supplierScopes()->firstOrCreate(['scope' => 'local']);

        $dualResponse = $this->actingAs($dualSupplier)
            ->withSession(['supplier_context' => 'import'])
            ->get(route('profile.edit'))
            ->assertOk();
        $dualXpath = $this->xpath($dualResponse->getContent());
        $switchForm = $dualXpath->query('//ul[@id="topbarUserMenuPopover"]//form[@data-portal-switch-form]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $switchForm);
        $this->assertSame(route('supplier-context.store'), $switchForm->getAttribute('action'));
        $this->assertSame('local', $dualXpath->query('.//input[@name="context"]', $switchForm)->item(0)->getAttribute('value'));

        $singleSupplier = User::factory()->create(['role' => 'supplier']);
        $singleSupplier->supplierScopes()->firstOrCreate(['scope' => 'import']);
        $singleResponse = $this->actingAs($singleSupplier)
            ->withSession(['supplier_context' => 'import'])
            ->get(route('profile.edit'))
            ->assertOk();
        $singleXpath = $this->xpath($singleResponse->getContent());
        $this->assertCount(0, $singleXpath->query('//ul[@id="topbarUserMenuPopover"]//*[@data-portal-switch-form or @data-portal-switch-link]'));

        $purchasing = User::factory()->create(['role' => 'purchasing']);
        $purchasingResponse = $this->actingAs($purchasing)
            ->get(route('profile.edit'))
            ->assertOk();
        $purchasingXpath = $this->xpath($purchasingResponse->getContent());
        $this->assertCount(0, $purchasingXpath->query('//ul[@id="topbarUserMenuPopover"]//*[@data-portal-switch-form or @data-portal-switch-link]'));
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        return new DOMXPath($document);
    }
}
