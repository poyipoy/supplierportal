<?php

namespace Tests\Feature\Negotiation;

use App\Exports\NegotiationEvidenceExport;
use App\Models\ExportJob;
use App\Models\User;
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
}
