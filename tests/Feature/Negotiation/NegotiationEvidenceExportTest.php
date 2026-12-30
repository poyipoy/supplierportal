<?php

namespace Tests\Feature\Negotiation;

use App\Exports\NegotiationEvidenceExport;
use App\Models\ExportJob;
use App\Models\User;
use App\Services\ExportProgressService;
use App\Support\PortalPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class NegotiationEvidenceExportTest extends TestCase
{
    use OpensNegotiationThreads, ProcurementFixtures, RefreshDatabase;

    public function test_evidence_is_scoped_sanitized_and_audited(): void
    {
        ['thread' => $thread, 'conversation' => $chat] = $this->openThread();
        $chat->messages()->create(['sender_id' => $this->purchasing->id, 'body' => '=SUM(A1:A2)']);
        $chat->messages()->create(['sender_id' => $this->purchasing->id, 'body' => 'secret-buyer-note', 'visibility' => 'internal']);
        Queue::fake();
        $url = route('negotiations.evidence.store', $thread);
        $this->actingAs($this->supplier)->postJson($url, ['include_internal' => true])->assertForbidden();
        $this->postJson($url)->assertOk();
        $job = ExportJob::sole();
        $this->assertSame(NegotiationEvidenceExport::class, $job->export_class);
        $this->assertSame('evidence_exported', $thread->auditEvents()->latest('seq')->first()->event);
        $book = (new NegotiationEvidenceExport(...$job->export_args))->render();
        $this->assertCount(5, $book->getSheetNames());
        $this->assertSame($thread->fresh()->audit_head_hash, $book->getSheet(0)->getCell('B3')->getValue());
        $this->assertSame(2, $book->getSheet(3)->getHighestRow());
        $this->assertSame("'=SUM(A1:A2)", $book->getSheet(3)->getCell('D2')->getValue());
        Storage::fake('private');
        $path = 'exports/'.$job->user_id.'/'.$job->id.'/evidence.xlsx';
        (new NegotiationEvidenceExport(...$job->export_args))->generateWorkbook($path, 'private');
        $job->update(['status' => ExportJob::STATUS_COMPLETED, 'file_path' => $path, 'expires_at' => now()->addHour()]);
        Storage::disk('private')->assertExists($path);
        $this->get(route('exports.download', $job))->assertOk();
        $this->assertNotContains('IP', $book->getSheet(4)->rangeToArray('A1:N1')[0]);
        $this->actingAs(User::factory()->create(['role' => 'supplier']))->postJson($url)->assertForbidden();
        $this->getJson(route('exports.status', $job))->assertForbidden();
        $this->get(route('exports.download', $job))->assertForbidden();
        $this->actingAs($this->purchasing)->postJson($url)->assertOk();
        $buyerExternal = ExportJob::where('user_id', $this->purchasing->id)->sole();
        $this->assertSame(2, (new NegotiationEvidenceExport(...$buyerExternal->export_args))->render()->getSheet(3)->getHighestRow());
        $this->postJson($url, ['include_internal' => true])->assertOk();
        $buyer = ExportJob::where('user_id', $this->purchasing->id)->latest('id')->firstOrFail();
        $this->assertSame(3, (new NegotiationEvidenceExport(...$buyer->export_args))->render()->getSheet(3)->getHighestRow());
        $this->actingAs(User::factory()->create(['role' => 'admin']))->getJson(route('admin.negotiations.grid-data'))->assertOk();
        $this->postJson($url)->assertOk();
        $adminJob = ExportJob::where('user_id', auth()->id())->sole();
        $adminBook = (new NegotiationEvidenceExport(...$adminJob->export_args))->render();
        $this->assertContains('IP', $adminBook->getSheet(4)->rangeToArray('A1:N1')[0]);
        $chat->participants()->where('user_id', $this->supplier->id)->update(['removed_at' => now()]);
        $this->actingAs($this->supplier)->get(route('exports.download', $job))->assertForbidden();
    }

    public function test_broken_audit_chain_is_explicit_in_evidence(): void
    {
        ['thread' => $thread] = $this->openThread();
        DB::table('negotiation_audit_events')->where('negotiation_thread_id', $thread->id)
            ->where('seq', 1)->update(['payload' => json_encode(['tampered' => true])]);
        Queue::fake();
        $this->actingAs($this->supplier)->postJson(route('negotiations.evidence.store', $thread))->assertOk();
        $book = (new NegotiationEvidenceExport(...ExportJob::sole()->export_args))->render();
        $this->assertSame(__('negotiation_workspace.evidence.audit_broken', ['seq' => 1]), $book->getSheet(0)->getCell('B2')->getValue());
    }

    public function test_evidence_dispatch_matches_async_export_contract_and_auto_downloads(): void
    {
        config(['negotiation.workspace_enabled' => true]);
        ['thread' => $thread, 'conversation' => $chat] = $this->openThread();
        Queue::fake();
        Storage::fake('private');

        $url = route('negotiations.evidence.store', $thread);

        // Supplier cannot escalate include_internal via query parameter (how async-export.js serializes form inputs).
        $this->actingAs($this->supplier)->postJson($url.'?include_internal=1')->assertForbidden();

        // Purchasing external export returns full async-export.js payload while preserving legacy keys.
        $externalResponse = $this->actingAs($this->purchasing)->postJson($url)
            ->assertOk()
            ->assertJsonStructure(['success', 'job_id', 'export_job_id', 'message', 'exports_url', 'status_url', 'cancel_url'])
            ->assertJsonPath('success', true);
        $externalJob = ExportJob::where('user_id', $this->purchasing->id)->latest('id')->firstOrFail();
        $this->assertSame($externalJob->getRouteKey(), $externalResponse->json('export_job_id'));
        $this->assertSame($externalJob->getRouteKey(), $externalResponse->json('job_id'));
        $this->assertSame(PortalPath::routePath('exports.status', $externalJob), $externalResponse->json('status_url'));
        $this->assertSame(PortalPath::routePath('exports.cancel', $externalJob), $externalResponse->json('cancel_url'));
        $this->assertSame(PortalPath::routePath('exports.index'), $externalResponse->json('exports_url'));
        $this->assertFalse($externalJob->export_args[3]);

        // Purchasing internal export submitted via query string sets include_internal=true.
        $this->actingAs($this->purchasing)->postJson($url.'?include_internal=1')->assertOk();
        $internalJob = ExportJob::where('user_id', $this->purchasing->id)->latest('id')->firstOrFail();
        $this->assertTrue($internalJob->export_args[3]);

        // Non-JSON fallback redirects to export history with an info flash message.
        $this->actingAs($this->supplier)->post($url)
            ->assertRedirect(route('exports.index'))
            ->assertSessionHas('info');

        // Admin dispatch -> status polling -> authorized XLSX download works end-to-end.
        $admin = User::factory()->create(['role' => 'admin']);
        $adminDispatch = $this->actingAs($admin)->postJson($url)->assertOk();
        $adminJob = ExportJob::where('user_id', $admin->id)->sole();
        $this->assertTrue($adminJob->export_args[3]);

        $path = 'exports/'.$adminJob->user_id.'/'.$adminJob->id.'/'.$adminJob->file_name;
        (new NegotiationEvidenceExport(...$adminJob->export_args))->generateWorkbook($path, 'private');
        $adminJob->update(['file_path' => $path, 'total_rows' => 5]);
        app(ExportProgressService::class)->complete($adminJob->id);

        $statusResponse = $this->actingAs($admin)->getJson($adminDispatch->json('status_url'))
            ->assertOk()
            ->assertJsonPath('status', ExportJob::STATUS_COMPLETED)
            ->assertJsonPath('file_name', $adminJob->file_name);
        $downloadUrl = $statusResponse->json('download_url');
        $this->assertNotEmpty($downloadUrl);
        $this->actingAs($admin)->get($downloadUrl)
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');

        // Workspace and Admin evidence views wire up async auto-download hooks.
        $purchasingHtml = $this->actingAs($this->purchasing)->get(route('purchasing.conversations.show', $chat))
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/id="negEvidenceFormExternal"[^>]*data-async-export/', $purchasingHtml);
        $this->assertMatchesRegularExpression('/id="negEvidenceFormInternal"[^>]*data-async-export/', $purchasingHtml);

        $supplierHtml = $this->actingAs($this->supplier)->get(route('supplier.conversations.show', $chat))
            ->assertOk()
            ->getContent();
        $this->assertMatchesRegularExpression('/id="negEvidenceFormExternal"[^>]*data-async-export/', $supplierHtml);
        $this->assertStringNotContainsString('negEvidenceFormInternal', $supplierHtml);

        $this->actingAs($admin)->get(route('admin.negotiations.index'))
            ->assertOk()
            ->assertSee('adminNegotiationEvidenceGrid', false)
            ->assertSee('adasi:ag-grid:action', false)
            ->assertSee('AdasiAsyncExport.startExport', false);
    }
}
