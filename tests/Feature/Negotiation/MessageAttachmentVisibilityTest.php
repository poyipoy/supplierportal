<?php

namespace Tests\Feature\Negotiation;

use App\Models\Attachment;
use App\Models\Conversation;
use App\Models\PurchaseRequisition;
use App\Policies\AttachmentPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Procurement\ProcurementFixtures;
use Tests\TestCase;

class MessageAttachmentVisibilityTest extends TestCase
{
    use ProcurementFixtures, RefreshDatabase;

    public function test_attachment_access_matches_the_message_channel_and_active_membership(): void
    {
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $chat = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
        foreach (['internal', 'external'] as $visibility) {
            $message = $chat->messages()->create(['sender_id' => $this->purchasing->id, 'body' => 'Document', 'visibility' => $visibility]);
            $attachment = $message->attachments()->create([
                'file_path' => 'attachments/test.pdf', 'file_name' => 'test.pdf', 'file_type' => 'application/pdf', 'uploaded_by' => $this->purchasing->id,
            ]);
            $policy = app(AttachmentPolicy::class);
            $this->assertTrue($policy->view($this->purchasing, $attachment));
            $this->assertSame($visibility === 'external', $policy->view($this->supplier, $attachment));
        }
        $chat->participants()->where('user_id', $this->supplier->id)->update(['removed_at' => now()]);
        $this->assertFalse($policy->view($this->supplier, $attachment));
    }

    public function test_http_downloads_and_invalid_content_follow_channel_policy(): void
    {
        Storage::fake('private');
        $this->setUpProcurementActors();
        $pr = $this->createRequisition();
        $chat = Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $this->purchasing->id,
            'supplier_user_id' => $this->supplier->id,
        ]);
        foreach (['external', 'internal'] as $visibility) {
            $this->actingAs($this->purchasing)->postJson(route('conversations.messages.store', $chat), [
                'body' => 'Document',
                'visibility' => $visibility,
                'attachments' => [UploadedFile::fake()->image('sample.png')],
            ])->assertOk();
            $attachment = $chat->messages()->reorder()->latest('id')->firstOrFail()->attachments()->sole();
            $response = $this->actingAs($this->supplier)->get(route('attachments.show', $attachment));
            $response->assertStatus($visibility === 'internal' ? 403 : 200);
            if ($visibility === 'external') {
                $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            }
        }
        $this->actingAs($this->purchasing)->postJson(route('conversations.messages.store', $chat), [
            'body' => 'Invalid file', 'attachments' => [UploadedFile::fake()->createWithContent('example.pdf', '<html>not a PDF</html>')],
        ])->assertUnprocessable();
        $this->assertDatabaseMissing('messages', ['body' => 'Invalid file']);

        Attachment::created(function (): void {
            throw new \RuntimeException('Simulated attachment persistence failure');
        });
        $before = Storage::disk('private')->allFiles('attachments');
        $this->postJson(route('conversations.messages.store', $chat), [
            'body' => 'Rolled back document', 'attachments' => [UploadedFile::fake()->image('rollback.png')],
        ])->assertServerError();
        $this->assertDatabaseMissing('messages', ['body' => 'Rolled back document']);
        $this->assertSame($before, Storage::disk('private')->allFiles('attachments'));
    }
}
