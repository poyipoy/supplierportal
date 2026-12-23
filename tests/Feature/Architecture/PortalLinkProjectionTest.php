<?php

namespace Tests\Feature\Architecture;

use App\Models\Attachment;
use App\Models\LocalPurchaseOrder;
use App\Models\SupplierScope;
use App\Models\User;
use App\Support\HashidCodec;
use App\Support\PortalContextCodec;
use App\Support\PortalLinkHtmlRewriter;
use App\Support\ServerTabsResponse;
use App\Support\WorkspaceShell;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Support\ReloadsPortalRoutes;
use Tests\TestCase;

class PortalLinkProjectionTest extends TestCase
{
    use RefreshDatabase;
    use ReloadsPortalRoutes;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reloadPortalRoutes([
            'portal_urls.context_urls.enabled' => true,
            'portal_urls.link_projection.enabled' => true,
            'portal_urls.long_hashids.enabled' => true,
            'portal_urls.long_hashids.length' => 24,
            'portal_urls.prefix.enabled' => true,
            'portal_urls.prefix.value' => 'v2/ADASI_PRD',
            'ui.workspace_shell.enabled' => true,
        ]);
    }

    public function test_portal_resources_config_integrity_and_strict_separation_from_sessions_and_public_routes(): void
    {
        $sessions = config('portal_sessions', []);
        $resources = config('portal_resources', []);

        $this->assertNotEmpty($resources);

        $sessionRoutes = array_column($sessions, 'route');
        $seenActions = array_keys($sessions);
        $router = Route::getRoutes();

        foreach ($resources as $action => $spec) {
            $this->assertMatchesRegularExpression('/\A[a-z0-9._-]{3,64}\z/', $action);
            $this->assertNotContains($action, $seenActions, "Duplicate action code {$action} across portal_sessions and portal_resources");
            $seenActions[] = $action;

            $routeName = (string) ($spec['route'] ?? '');
            $this->assertNotSame('', $routeName);
            $this->assertNotContains($routeName, $sessionRoutes, "Route {$routeName} overlaps with portal_sessions");

            $route = $router->getByName($routeName);
            $this->assertNotNull($route, "Missing route {$routeName} referenced by portal_resources.{$action}");
            $this->assertContains('GET', $route->methods(), "Route {$routeName} must support GET");

            $middlewares = $route->gatherMiddleware();
            $this->assertContains('auth', $middlewares, "Route {$routeName} must require auth middleware");
            $this->assertNotContains('guest', $middlewares, "Route {$routeName} must not be a guest route");
            $this->assertNotContains('mfa.pending', $middlewares, "Route {$routeName} must not be an MFA pending route");

            $classification = WorkspaceShell::classifyRoute($route);
            $this->assertNotSame(
                WorkspaceShell::CLASS_SHELL_PAGE,
                $classification,
                "Route {$routeName} is CLASS_SHELL_PAGE and belongs in portal_sessions, not portal_resources"
            );

            $this->assertSame(
                $route->parameterNames(),
                $spec['params'] ?? [],
                "Parameter mismatch for portal_resources.{$action} ({$routeName})"
            );
        }
    }

    public function test_html_rewriter_projects_links_on_local_procurement_and_advance_monitoring_without_corrupting_scripts(): void
    {
        $finance = User::factory()->create(['role' => 'finance']);
        $localSupplier = User::factory()->create(['role' => 'supplier']);
        SupplierScope::firstOrCreate(['supplier_id' => $localSupplier->id, 'scope' => 'local']);

        $po = LocalPurchaseOrder::create([
            'po_number' => 'PNR260999',
            'supplier_id' => $localSupplier->id,
            'po_date' => '2026-11-11',
            'total_amount' => '100000000.00',
            'currency' => 'IDR',
            'status' => 'OPEN',
            'source' => 'MANUAL',
            'created_by' => $finance->id,
        ]);

        $attachment = Attachment::create([
            'attachable_type' => LocalPurchaseOrder::class,
            'attachable_id' => $po->id,
            'file_path' => 'attachments/2026/11/sample.pdf',
            'file_name' => 'PNR260999.pdf',
            'file_type' => 'application/pdf',
            'uploaded_by' => $finance->id,
        ]);

        $appUuid = (string) config('portal_urls.context_urls.app_uuid');

        // 1. Embedded Local PO & GR page + MMT satellite fragment: Create New PO, PO show, and PDF attachment links are projected without corrupting JSON scripts
        $poResp = $this->actingAs($finance)->get(route('finance.local-procurement.index', ['_embed' => 1]));
        $poResp->assertOk();
        $poHtml = $poResp->getContent();

        $expectedCreateCtx = PortalContextCodec::project(route('finance.local-procurement.create'), $finance, lossless: true);
        $expectedShowCtx = PortalContextCodec::project(route('finance.local-procurement.show', $po), $finance, lossless: true);
        $expectedPdfCtx = PortalContextCodec::projectResource(route('attachments.show', $attachment), $finance, lossless: true);

        $this->assertNotNull($expectedCreateCtx);
        $this->assertNotNull($expectedShowCtx);
        $this->assertNotNull($expectedPdfCtx);

        $this->assertStringContainsString(htmlspecialchars($expectedCreateCtx, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $poHtml);
        $this->assertStringNotContainsString('href="'.route('finance.local-procurement.create').'"', $poHtml);
        $this->assertSame(
            1,
            preg_match('/<script\s+type="application\/json"\s+data-adasi-grid-config>(.*?)<\/script>/s', $poHtml, $gridConfigMatch),
            'Rewriter must keep embedded AG Grid JSON config script intact.'
        );
        $decodedGridConfig = json_decode($gridConfigMatch[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('local_procurement.purchase_orders', $decodedGridConfig['tableKey'] ?? null);

        $poSatelliteResp = $this->actingAs($finance)
            ->withHeader(ServerTabsResponse::HEADER, '1')
            ->get(route('finance.local-procurement.satellite', ['purchaseOrder' => $po, 'tab' => 'documents']));
        $poSatelliteResp->assertOk();
        $poSatellitePayload = $poSatelliteResp->json();
        $this->assertStringContainsString(htmlspecialchars($expectedShowCtx, ENT_QUOTES | ENT_HTML5, 'UTF-8'), (string) ($poSatellitePayload['nav'] ?? ''));
        $this->assertStringNotContainsString('href="'.route('finance.local-procurement.show', $po).'"', (string) ($poSatellitePayload['nav'] ?? ''));
        $this->assertStringContainsString(htmlspecialchars($expectedPdfCtx, ENT_QUOTES | ENT_HTML5, 'UTF-8'), (string) ($poSatellitePayload['html'] ?? ''));
        $this->assertStringNotContainsString('href="'.route('attachments.show', $attachment).'"', (string) ($poSatellitePayload['html'] ?? ''));

        // 2. Embedded Advance Monitoring page & ServerTabs JSON fragment: queue tab + q filter are projected cleanly
        $advResp = $this->flushHeaders()->actingAs($finance)->get(route('finance.ga-claims.advances.index', ['_embed' => 1, 'q' => 'MEDI']));
        $advResp->assertOk();
        $advHtml = $advResp->getContent();

        $expectedShortfallCtx = PortalContextCodec::project(
            route('finance.ga-claims.advances.index', ['queue' => 'awaiting_shortfall_payment', 'q' => 'MEDI']),
            $finance,
            lossless: true
        );
        $this->assertNotNull($expectedShortfallCtx);
        $this->assertStringContainsString(htmlspecialchars($expectedShortfallCtx, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $advHtml);

        $tabsJsonResp = $this->actingAs($finance)
            ->withHeader(ServerTabsResponse::HEADER, '1')
            ->get(route('finance.ga-claims.advances.index', ['queue' => 'awaiting_shortfall_payment', 'q' => 'MEDI']));
        $tabsJsonResp->assertOk();
        $tabsPayload = $tabsJsonResp->json();
        $this->assertIsString($tabsPayload['nav'] ?? null);
        $this->assertStringContainsString('/v2/ADASI_PRD/'.$appUuid.'?favoriteContext=', $tabsPayload['nav']);
        $this->assertStringNotContainsString('href="'.route('finance.ga-claims.advances.index'), $tabsPayload['nav']);

        // 3. Raw HTML rewriter protects <script>, <style>, <textarea>, Alpine :href, signed URLs, and lossless guard
        $sampleHtml = implode("\n", [
            '<script>const raw = "<a href=\"/v2/ADASI_PRD/finance/local-procurement/create\">inside script</a>";</script>',
            '<style>/* <a href="/v2/ADASI_PRD/finance/local-procurement/create"> */</style>',
            '<textarea><a href="/v2/ADASI_PRD/finance/local-procurement/create">inside textarea</a></textarea>',
            '<a :href="dynamicUrl" x-bind:href="otherUrl" href="/v2/ADASI_PRD/finance/local-procurement/create">Create</a>',
            '<a href="/v2/ADASI_PRD/finance/local-procurement?unknown_param=keepme">Lossless skip</a>',
            '<a href="/v2/ADASI_PRD/finance/local-procurement?signature=abc123">Signed skip</a>',
            '<a href="/v2/ADASI_PRD/profile/security">Security</a>',
        ]);

        $rewritten = PortalLinkHtmlRewriter::rewriteHtml($sampleHtml, $finance, null, 'http://localhost', '');
        $this->assertStringContainsString('<script>const raw = "<a href=\"/v2/ADASI_PRD/finance/local-procurement/create\">inside script</a>";</script>', $rewritten);
        $this->assertStringContainsString('<style>/* <a href="/v2/ADASI_PRD/finance/local-procurement/create"> */</style>', $rewritten);
        $this->assertStringContainsString('<textarea><a href="/v2/ADASI_PRD/finance/local-procurement/create">inside textarea</a></textarea>', $rewritten);
        $this->assertStringContainsString(':href="dynamicUrl" x-bind:href="otherUrl"', $rewritten);
        $this->assertStringContainsString('href="/v2/ADASI_PRD/finance/local-procurement?unknown_param=keepme"', $rewritten);
        $this->assertStringContainsString('href="/v2/ADASI_PRD/finance/local-procurement?signature=abc123"', $rewritten);
        $this->assertStringNotContainsString('href="/v2/ADASI_PRD/profile/security"', $rewritten);
    }

    public function test_resource_resolver_security_matrix_sec01_through_sec08_and_password_confirm_and_rollback(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $finance = User::factory()->create(['role' => 'finance']);
        $qc = User::factory()->create(['role' => 'qc']);
        $importSupplier = User::factory()->create(['role' => 'supplier']);
        $targetUser = User::factory()->create(['role' => 'purchasing']);

        // SEC-01: workspaceConfig contextLinks.resourceMap is filtered strictly by role & supplier scope
        $financeShell = $this->actingAs($finance)->get(route('finance.dashboard'))->assertOk()->getContent();
        $financeConfig = $this->extractWorkspaceConfig($financeShell);
        $this->assertTrue($financeConfig['contextLinks']['linkProjection']);
        $financeResources = array_column($financeConfig['contextLinks']['resourceMap'], 'route');
        $this->assertContains('finance.vouchers.print', $financeResources);
        $this->assertContains('profile.security', $financeResources);
        $this->assertNotContains('admin.users.edit', $financeResources);
        $this->assertNotContains('shared.pdf.purchase-order', $financeResources);

        $importSupplierShell = $this->actingAs($importSupplier)->get(route('supplier.dashboard'))->assertOk()->getContent();
        $importResources = array_column($this->extractWorkspaceConfig($importSupplierShell)['contextLinks']['resourceMap'], 'route');
        $this->assertContains('shared.pdf.purchase-order', $importResources);
        $this->assertNotContains('local-supplier.invoices.receipt.print', $importResources);
        $this->assertNotContains('finance.vouchers.print', $importResources);

        // SEC-02: cross-role and cross-scope resource context URL returns 404 without Location header
        $adminUserEditResource = PortalContextCodec::projectResource(route('admin.users.edit', $targetUser), $admin);
        $this->assertNotNull($adminUserEditResource);

        $this->actingAs($qc)
            ->get($adminUserEditResource)
            ->assertNotFound()
            ->assertHeaderMissing('Location');

        $localReceiptPrintResource = PortalContextCodec::projectResource(
            route('local-supplier.invoices.receipt.print', ['invoice' => HashidCodec::encode(1)]),
            null
        );
        $this->assertNotNull($localReceiptPrintResource);

        $this->actingAs($importSupplier)
            ->get($localReceiptPrintResource)
            ->assertNotFound()
            ->assertHeaderMissing('Location');

        // SEC-03: session payload cannot resolve a resource action (404)
        $appUrlBase = '/v2/ADASI_PRD/'.config('portal_urls.context_urls.app_uuid');
        $spoofedSessionAsResource = PortalContextCodec::encodeScv2Payload('Security', 'resprfsec0r000', '', PortalContextCodec::TYPE);
        $this->actingAs($finance)
            ->get($appUrlBase.'?favoriteContext='.rawurlencode($spoofedSessionAsResource).'&LogicalId='.rawurlencode('lid://adasi.portal.shared'))
            ->assertNotFound();

        // SEC-04: raw integer ID on hashed resource param -> 404; tampered LogicalId -> 400
        $rawIntResourcePayload = PortalContextCodec::encodeScv2Payload('Edit User', 'resadmusred000', 'user='.$targetUser->id, PortalContextCodec::TYPE_RESOURCE);
        $this->actingAs($admin)
            ->get($appUrlBase.'?favoriteContext='.rawurlencode($rawIntResourcePayload).'&LogicalId='.rawurlencode('lid://adasi.portal.admin'))
            ->assertNotFound();

        $tamperedLogicalPayload = PortalContextCodec::encodeScv2Payload('Security', 'resprfsec0r000', '', PortalContextCodec::TYPE_RESOURCE);
        $this->actingAs($finance)
            ->get($appUrlBase.'?favoriteContext='.rawurlencode($tamperedLogicalPayload).'&LogicalId='.rawurlencode('lid://adasi.portal.admin'))
            ->assertStatus(400);

        // SEC-07: _embed=1 and Sec-Fetch-Dest: iframe are forbidden (403); top-level returns 302 with DENY + no-store
        $securityResourceUrl = PortalContextCodec::projectResource(route('profile.security'), $finance);
        $this->assertNotNull($securityResourceUrl);

        $this->actingAs($finance)->get($securityResourceUrl.'&_embed=1')->assertForbidden();
        $this->actingAs($finance)->get($securityResourceUrl, ['Sec-Fetch-Dest' => 'iframe'])->assertForbidden();

        $redirectResp = $this->actingAs($finance)->get($securityResourceUrl);
        $redirectResp->assertRedirect(route('profile.security'))
            ->assertHeader('X-Frame-Options', 'DENY');
        $this->assertStringContainsString('no-store', (string) $redirectResp->headers->get('Cache-Control'));

        // SEC-08: disallowed query on resource -> 400; allowed query (?branch=deltamas&format=nominative) succeeds with 302
        $disallowedQueryPayload = PortalContextCodec::encodeScv2Payload('Voucher', 'resfincvp0r000', 'claim='.HashidCodec::encode(1).'&email=leak@example.com', PortalContextCodec::TYPE_RESOURCE);
        $this->actingAs($finance)
            ->get($appUrlBase.'?favoriteContext='.rawurlencode($disallowedQueryPayload).'&LogicalId='.rawurlencode('lid://adasi.portal.finance'))
            ->assertStatus(400);

        $voucherPrintUrl = route('finance.ga-claims.voucher.print', ['claim' => HashidCodec::encode(1), 'branch' => 'deltamas', 'format' => 'nominative']);
        $projectedVoucherPrint = PortalContextCodec::projectResource($voucherPrintUrl, $finance);
        $this->assertNotNull($projectedVoucherPrint);
        $this->actingAs($finance)
            ->get($projectedVoucherPrint)
            ->assertRedirect($voucherPrintUrl);

        // SEC-08: inline=1 & download=1 are allowlisted on PDF print routes, while non-boolean values return 400
        $poInlineUrl = route('shared.pdf.purchase-order', ['id' => HashidCodec::encode(1), 'inline' => '1']);
        $projectedPoInline = PortalContextCodec::projectResource($poInlineUrl, $admin);
        $this->assertNotNull($projectedPoInline);
        $this->actingAs($admin)->get($projectedPoInline)->assertRedirect($poInlineUrl);

        $voucherDownloadUrl = route('finance.vouchers.print', ['voucher' => HashidCodec::encode(1), 'download' => '1']);
        $projectedVoucherDownload = PortalContextCodec::projectResource($voucherDownloadUrl, $finance);
        $this->assertNotNull($projectedVoucherDownload);
        $this->actingAs($finance)->get($projectedVoucherDownload)->assertRedirect($voucherDownloadUrl);

        $invalidInlinePayload = PortalContextCodec::encodeScv2Payload('PO PDF', 'respdfpo00r000', 'id='.HashidCodec::encode(1).'&inline=javascript', PortalContextCodec::TYPE_RESOURCE);
        $this->actingAs($admin)
            ->get($appUrlBase.'?favoriteContext='.rawurlencode($invalidInlinePayload).'&LogicalId='.rawurlencode('lid://adasi.portal.shared'))
            ->assertStatus(400);

        // password.confirm route: resource resolver redirects 302 to target, and target still enforces password confirmation
        $adminEditRedirect = $this->actingAs($admin)->get($adminUserEditResource);
        $adminEditRedirect->assertRedirect(route('admin.users.edit', $targetUser));
        $this->actingAs($admin)
            ->get((string) $adminEditRedirect->headers->get('Location'))
            ->assertRedirect(route('password.confirm'));

        // Instant rollback: turning PORTAL_LINK_PROJECTION_ENABLED=false stops HTML rewriting & disables type=resource (404)
        $this->reloadPortalRoutes([
            'portal_urls.context_urls.enabled' => true,
            'portal_urls.link_projection.enabled' => false,
            'portal_urls.long_hashids.enabled' => true,
            'portal_urls.long_hashids.length' => 24,
            'portal_urls.prefix.enabled' => true,
            'portal_urls.prefix.value' => 'v2/ADASI_PRD',
            'ui.workspace_shell.enabled' => true,
        ]);

        $this->actingAs($finance)->get($securityResourceUrl)->assertNotFound();

        $rollbackHtml = $this->actingAs($finance)->get(route('finance.local-procurement.index', ['_embed' => 1]))->assertOk()->getContent();
        $this->assertStringContainsString('href="'.route('finance.local-procurement.create').'"', $rollbackHtml);
    }

    /**
     * @return array<string, mixed>
     */
    private function extractWorkspaceConfig(string $html): array
    {
        $this->assertMatchesRegularExpression('/window\.AdasiWorkspaceShellConfig\s*=\s*JSON\.parse\(\'(.*?)\'\);/s', $html);
        preg_match('/window\.AdasiWorkspaceShellConfig\s*=\s*JSON\.parse\(\'(.*?)\'\);/s', $html, $matches);
        $decodedLiteral = json_decode('"'.str_replace('"', '\\"', $matches[1]).'"', true, flags: JSON_THROW_ON_ERROR);

        return json_decode($decodedLiteral, true, flags: JSON_THROW_ON_ERROR);
    }
}
