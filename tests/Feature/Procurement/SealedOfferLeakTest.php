<?php

namespace Tests\Feature\Procurement;

use App\Http\Middleware\LimitOperationalRequests;
use App\Models\ExportJob;
use App\Models\PurchaseRequisition;
use App\Models\Quotation;
use App\Models\User;
use App\Services\Negotiation\OfferVersionRecorder;
use App\Support\Export\ExportDefinitions;
use App\Support\Grid\TableViewRegistry;
use App\Support\Ui\LookupRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use ReflectionClass;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Tests\TestCase;

/**
 * Walks every GET route the internal roles can reach while a requisition is
 * sealed, and every export they can generate, and looks for the sealed values.
 * A route that takes a parameter this test does not know fails it, so a new read
 * path cannot go unchecked.
 */
class SealedOfferLeakTest extends TestCase
{
    use RefreshDatabase;
    use SealedBiddingFixtures;

    private const INTERNAL_ROLES = ['purchasing', 'admin', 'qc', 'finance', 'ga'];

    /** Parameters of records that never hold a sealed quotation value. */
    private const UNRELATED_PARAMETERS = [
        'po_id' => 'no purchase order can exist for a sealed requisition',
        'award_id' => 'no award can exist for a sealed requisition',
        'purchaseOrder' => 'no purchase order can exist for a sealed requisition',
        'shipment' => 'shipments follow a purchase order',
        'shipmentItem' => 'shipments follow a purchase order',
        'claim' => 'claims follow a QC inspection of a purchase order',
        'inspection_id' => 'inspections follow a purchase order',
        'invoice' => 'Local core, reads no Import quotation',
        'grHistory' => 'Local core, reads no Import quotation',
        'transfer' => 'Local core, reads no Import quotation',
        'goodsReceipt' => 'Local core, reads no Import quotation',
        'procurementImport' => 'Local core, reads no Import quotation',
        'poDocumentBatch' => 'Local core, reads no Import quotation',
        'paymentVoucher' => 'Local core, reads no Import quotation',
        'voucher' => 'Local core, reads no Import quotation',
        'batch' => 'Local core, reads no Import quotation',
        'paymentItem' => 'Local core, reads no Import quotation',
        'draft' => 'GA and voucher drafts, reads no Import quotation',
        'draftDocument' => 'GA and voucher drafts, reads no Import quotation',
        'employee' => 'employee master, reads no Import quotation',
        'department' => 'department master, reads no Import quotation',
        'document' => 'vendor and Local documents, reads no Import quotation',
        'vendorBankAccount' => 'vendor bank accounts, reads no Import quotation',
        'supplierAudit' => 'supplier audits, reads no Import quotation',
        'attempt' => 'supplier registration, reads no Import quotation',
        'changeRequest' => 'vendor change request, reads no Import quotation',
        'announcement' => 'announcements are written by hand',
        'maintenance' => 'maintenance records are written by hand',
        'profileKey' => 'menu access profiles',
        'printJob' => 'opaque client token, the page holds no server data',
        'recordJob' => 'opaque client token, the page holds no server data',
        'pageUuid' => 'redirects to a named page that this walk covers',
    ];

    /** Routes that cannot be walked, independent of the seal. */
    private const SKIPPED_ROUTES = [
        'admin.users.show' => 'registered by the resource route, but the controller has no show method',
    ];

    /** @var array<string, mixed> */
    private array $fixture;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'procurement.sealed_bidding_enabled' => true,
            'negotiation.workspace_enabled' => true,
            'negotiation.counter_offer_enabled' => true,
        ]);
        $this->withoutMiddleware([LimitOperationalRequests::class, ThrottleRequests::class]);
        $this->setUpProcurementActors();
        $this->freezeClock();

        $sealed = $this->sealedRequisition();
        $negotiable = $this->negotiable($sealed);
        // A revision posted into the chat, as a resubmitted quotation would.
        DB::transaction(function () use ($negotiable): void {
            PurchaseRequisition::whereKey($negotiable['quotation']->pr_id)->lockForUpdate()->firstOrFail();
            app(OfferVersionRecorder::class)->recordSupplierOffer(
                Quotation::whereKey($negotiable['quotation']->id)->lockForUpdate()->firstOrFail(), 'offer', null, $this->supplier,
            );
        });
        $second = $this->markedSupplier('Sealed Supplier Dua');
        $this->markedQuotation($sealed, $second, 2);

        // Same material, not sealed: comparison and history pages are not empty.
        $open = $this->createRequisition([[], []], 'submitted');
        $plain = $this->markedSupplier('Open Supplier Tiga');
        $openQuotation = Quotation::create([
            'pr_id' => $open->id, 'supplier_id' => $plain->id, 'currency' => 'USD', 'exchange_rate_id' => $this->usdRate->id,
            'status' => Quotation::STATUS_SUBMITTED, 'submitted_at' => now(),
        ]);
        foreach ($open->items as $item) {
            $openQuotation->items()->create(['pr_item_id' => $item->id, 'is_available' => true, 'price_per_kg' => 1.25, 'amount' => 188.13]);
        }

        $attachment = $negotiable['quotation']->items->first()->attachments()->create([
            'file_path' => 'attachments/sealed-mtc.pdf', 'file_name' => 'sealed-mtc.pdf', 'file_type' => 'application/pdf', 'uploaded_by' => $this->supplier->id,
        ]);

        $this->fixture = [
            'pr' => $sealed,
            'open' => $open,
            'quotation' => $negotiable['quotation'],
            'thread' => $negotiable['thread'],
            'conversation' => $negotiable['conversation'],
            'attachment' => $attachment,
            'supplier' => $this->supplier,
            'users' => [
                'purchasing' => $this->purchasing,
                'admin' => $this->adminUser(),
                'qc' => User::factory()->create(['role' => 'qc', 'is_active' => true]),
                'finance' => User::factory()->create(['role' => 'finance', 'is_active' => true]),
                'ga' => User::factory()->create(['role' => 'ga', 'is_active' => true]),
            ],
        ];
    }

    public function test_no_page_feed_or_lookup_shows_a_sealed_value(): void
    {
        $leaks = [];
        foreach (self::INTERNAL_ROLES as $role) {
            foreach ($this->requestsFor($role) as $url => $json) {
                $response = $this->fetch($role, $url, $json);
                $this->assertLessThan(500, $response->getStatusCode(), "$role $url");
                $found = $this->markersIn($this->bodyOf($response), $this->markerStrings());
                if ($found !== []) {
                    $leaks[] = "$role $url => ".implode(', ', array_slice($found, 0, 4));
                }
            }
        }

        $this->assertSame([], $leaks, implode("\n", $leaks));
    }

    public function test_the_walk_reaches_the_pages_that_list_the_sealed_quotations(): void
    {
        foreach ($this->primarySurfaces() as $url => $json) {
            $response = $this->fetch('purchasing', $url, $json)->assertOk();
            $this->assertStringContainsString($this->supplier->name, $this->bodyOf($response), $url);
        }
    }

    public function test_the_same_pages_show_the_values_once_the_offers_are_opened(): void
    {
        $this->freezeClock(self::AFTER_DEADLINE);
        $this->actingAs($this->purchasing)->post(route('purchasing.requisitions.open-offers', $this->fixture['pr']))->assertSessionHas('success');

        $surfaces = $this->primarySurfaces() + [
            route('purchasing.comparison.inter-supplier', ['pr_id' => $this->fixture['pr']->hash]) => false,
            route('purchasing.comparison.vs-best.grid-data') => true,
            route('purchasing.conversations.show', $this->fixture['conversation']) => false,
            route('negotiations.versions.index', $this->fixture['thread']) => true,
        ];
        foreach ($surfaces as $url => $json) {
            $response = $this->fetch('purchasing', $url, $json)->assertOk();
            $this->assertNotSame([], $this->markersIn($this->bodyOf($response), $this->markerStrings()), $url);
        }
        $this->assertNotSame([], $this->markersIn($this->exportedText(route('purchasing.export.quotations')), $this->markerStrings()));
    }

    public function test_the_revision_is_really_in_the_chat_the_walk_reads(): void
    {
        $this->assertSame(1, $this->fixture['conversation']->messages()->whereNotNull('negotiation_offer_version_id')->count());
    }

    public function test_no_generated_export_contains_a_sealed_value(): void
    {
        $exports = [
            route('purchasing.export.quotations'),
            route('purchasing.export.requisitions'),
            route('purchasing.export.requisitions.detail', $this->fixture['pr']),
            route('purchasing.export.purchase-orders'),
            route('purchasing.export.price-history'),
        ];
        foreach ($exports as $url) {
            $this->assertSame([], $this->markersIn($this->exportedText($url), $this->markerStrings()), $url);
        }

        $this->actingAs($this->purchasing)
            ->post(route('purchasing.export.quotations.detail', $this->fixture['quotation']))
            ->assertStatus(403);
        foreach (['purchasing', 'admin'] as $role) {
            $this->actingAs($this->fixture['users'][$role])
                ->post(route('negotiations.evidence.store', $this->fixture['thread']))
                ->assertStatus(403);
        }
    }

    public function test_an_old_quotation_attachment_is_not_served_while_sealed(): void
    {
        foreach (['purchasing', 'admin'] as $role) {
            $this->actingAs($this->fixture['users'][$role])
                ->get(route('attachments.show', $this->fixture['attachment']))
                ->assertForbidden();
        }
    }

    public function test_no_stored_notification_carries_a_sealed_value(): void
    {
        $this->assertSame([], $this->markersIn(DB::table('notifications')->pluck('data')->implode("\n"), $this->markerStrings()));
    }

    /** Pages that exist to show the offers: every one must list them, sealed or not. */
    private function primarySurfaces(): array
    {
        $pr = $this->fixture['pr'];

        return [
            route('purchasing.requisitions.show', $pr) => false,
            route('purchasing.quotations.show', $this->fixture['quotation']) => false,
            route('purchasing.quotations.grid-data') => true,
            route('purchasing.requisitions.lines.show', [$pr, $pr->items->first()]) => false,
        ];
    }

    private function fetch(string $role, string $url, bool $json): TestResponse
    {
        $this->actingAs($this->fixture['users'][$role]);

        return $json ? $this->getJson($url) : $this->get($url);
    }

    private function bodyOf(TestResponse $response): string
    {
        $content = $response->baseResponse instanceof StreamedResponse
            ? $response->streamedContent()
            : $response->getContent();

        return is_string($content) ? $content.' '.$response->headers->get('Location', '') : '';
    }

    /** Dispatches the export as Purchasing and reads every cell of the file it produced. */
    private function exportedText(string $url): string
    {
        $before = ExportJob::query()->max('id') ?? 0;
        $this->actingAs($this->purchasing)->post($url);
        $job = ExportJob::query()->where('id', '>', $before)->sole();
        $this->assertSame('completed', $job->status, $url.' '.$job->error_message);

        $path = Storage::disk($job->disk)->path('exports/'.$job->user_id.'/'.$job->getKey().'/'.$job->file_name);
        if (! is_file($path)) {
            $path = Storage::disk($job->disk)->path($job->file_name);
        }
        $text = '';
        foreach (IOFactory::load($path)->getAllSheets() as $sheet) {
            foreach ($sheet->toArray(null, true, true) as $row) {
                $text .= ' '.implode(' | ', array_map('strval', $row));
            }
        }

        return $text;
    }

    /**
     * Every GET URL the role may reach, with query variants for the pages that
     * only read offers once a filter is chosen.
     *
     * @return array<string, bool> URL => request as JSON
     */
    private function requestsFor(string $role): array
    {
        $requests = [];
        foreach (app('router')->getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true) || ! $this->reachableBy($route, $role)) {
                continue;
            }
            $name = (string) $route->getName();
            if (isset(self::SKIPPED_ROUTES[$name])) {
                continue;
            }
            foreach ($this->parameterSets($route) as $parameters) {
                $url = route($name, $parameters);
                $json = str_contains($name, 'grid-data') || str_ends_with($name, '.data');
                $requests[$url] = $json;
                if ($json) {
                    $requests[$url.(str_contains($url, '?') ? '&' : '?').'mode=infinite&startRow=0&endRow=100'] = true;
                }
                foreach ($this->queryVariants($name) as $query) {
                    $requests[route($name, $parameters + $query)] = $json || ($query['view'] ?? null) === 'json';
                }
            }
        }
        $this->assertGreaterThan(20, count($requests), $role);

        return $requests;
    }

    private function reachableBy(Route $route, string $role): bool
    {
        $middleware = $route->gatherMiddleware();
        foreach ($middleware as $entry) {
            if (is_string($entry) && str_starts_with($entry, 'role:')) {
                return in_array($role, explode(',', substr($entry, 5)), true);
            }
        }

        return in_array('auth', $middleware, true);
    }

    /** @return list<array<string, mixed>> */
    private function parameterSets(Route $route): array
    {
        $sets = [[]];
        foreach ($route->parameterNames() as $parameter) {
            $values = $this->valuesFor($parameter, (string) $route->getName());
            if ($values === null) {
                $this->assertArrayHasKey($parameter, self::UNRELATED_PARAMETERS, "Route {$route->getName()} takes {{$parameter}}: give the leak walk a value for it, or record why it cannot show a sealed quotation.");

                return [];
            }
            $next = [];
            foreach ($sets as $set) {
                foreach ($values as $value) {
                    $next[] = $set + [$parameter => $value];
                }
            }
            $sets = $next;
        }

        return $sets;
    }

    /** @return ?list<mixed> */
    private function valuesFor(string $parameter, string $routeName): ?array
    {
        /** @var PurchaseRequisition $pr */
        $pr = $this->fixture['pr'];

        return match ($parameter) {
            'requisition', 'purchaseRequisition', 'pr_id' => [$pr->hash],
            'prItem' => [$pr->items->first()->hash],
            'quotation', 'quotation_id' => [$this->fixture['quotation']->hash],
            'negotiation' => [$this->fixture['thread']->getRouteKey()],
            'attachment' => [$this->fixture['attachment']->hash],
            'user', 'vendor' => [$this->fixture['supplier']->hash],
            'entityType' => ['import-pr'],
            'hash' => [$pr->hash],
            'exportJob' => [$this->dispatchedExport()->hash],
            'entity' => array_keys((new ReflectionClass(LookupRegistry::class))->getConstant('ROLE_ALLOWLIST')),
            'exportKey' => array_keys((new ReflectionClass(ExportDefinitions::class))->getConstant('DEFINITIONS')),
            'tableKey' => TableViewRegistry::keys(),
            'printKey' => ['purchasing.quotations'],
            'id' => match (true) {
                str_contains($routeName, 'quotations') => [$this->fixture['quotation']->hash],
                str_contains($routeName, 'conversations') => [$this->fixture['conversation']->hash],
                str_contains($routeName, 'purchase-order'), str_contains($routeName, 'inspection') => [],
                default => null,
            },
            default => null,
        };
    }

    /** @return list<array<string, mixed>> */
    private function queryVariants(string $name): array
    {
        $pr = $this->fixture['pr'];
        $item = $pr->items->first();
        $material = ['material_name' => $item->material_name, 'shape' => $item->shape];

        return match (true) {
            str_starts_with($name, 'purchasing.comparison.inter-supplier') => [['pr_id' => $pr->hash], ['pr_id' => $pr->hash, 'currency' => 'USD'], ['pr_id' => $this->fixture['open']->hash]],
            str_starts_with($name, 'purchasing.comparison.historical') => [['pr_id' => $pr->hash], $material + ['view' => 'json'], $material + ['view' => 'json', 'history' => 1], ['pr_id' => $pr->hash, 'view' => 'json']],
            str_starts_with($name, 'purchasing.comparison.vs-best') => [$material],
            $name === 'ui.lookups.index' => [['pr' => $pr->hash]],
            $name === 'exports.search-suggestions', $name === 'exports.document-lookup' => [['export_key' => 'purchasing.quotations', 'q' => 'REQ']],
            default => [],
        };
    }

    private function dispatchedExport(): ExportJob
    {
        $job = ExportJob::query()->where('user_id', $this->purchasing->id)->first();
        if ($job === null) {
            $this->actingAs($this->purchasing)->post(route('purchasing.export.quotations'));
            $job = ExportJob::query()->sole();
        }

        return $job;
    }
}
