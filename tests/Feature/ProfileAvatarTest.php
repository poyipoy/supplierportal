<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\ConversationParticipant;
use App\Models\FileInspection;
use App\Models\Message;
use App\Models\Period;
use App\Models\PurchaseRequisition;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ProfileAvatarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProfileAvatarTest extends TestCase
{
    use RefreshDatabase;

    private function makeGdImageUpload(string $filename, int $width, int $height, string $format = 'jpeg', ?string $injectComment = null): UploadedFile
    {
        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, 24, 96, 168);
        imagefilledrectangle($img, 0, 0, $width, $height, $bg);

        $tmp = tempnam(sys_get_temp_dir(), 'avatar_test_');
        if ($format === 'png') {
            imagepng($img, $tmp);
            $mime = 'image/png';
        } else {
            imagejpeg($img, $tmp, 90);
            $mime = 'image/jpeg';
            if ($injectComment !== null) {
                $bytes = file_get_contents($tmp);
                $comPayload = pack('n', strlen($injectComment) + 2).$injectComment;
                $patched = substr($bytes, 0, 2)."\xFF\xFE".$comPayload.substr($bytes, 2);
                file_put_contents($tmp, $patched);
            }
        }
        unset($img);

        return new UploadedFile($tmp, $filename, $mime, null, true);
    }

    private function createImportSupplier(string $name, string $companyName): User
    {
        $supplierUser = User::factory()->create([
            'name' => $name,
            'role' => 'supplier',
        ]);
        $supplierUser->supplierScopes()->delete();
        $supplierUser->supplierScopes()->firstOrCreate(['scope' => 'import']);
        Supplier::create([
            'user_id' => $supplierUser->id,
            'company_name' => $companyName,
            'pic_name' => $name,
            'pic_email' => $supplierUser->email,
        ]);

        return $supplierUser;
    }

    private function createConversationBetween(User $purchasing, User $supplier): Conversation
    {
        $period = Period::create([
            'name' => 'Avatar Period '.uniqid(),
            'month' => 12,
            'year' => 2026,
            'status' => 'open',
            'created_by' => $purchasing->id,
        ]);

        $pr = PurchaseRequisition::create([
            'period_id' => $period->id,
            'pr_number' => 'PR-AVATAR-'.uniqid(),
            'status' => PurchaseRequisition::STATUS_SUBMITTED,
            'created_by' => $purchasing->id,
        ]);

        return Conversation::create([
            'conversable_type' => PurchaseRequisition::class,
            'conversable_id' => $pr->id,
            'purchasing_user_id' => $purchasing->id,
            'supplier_user_id' => $supplier->id,
            'status' => Conversation::STATUS_OPEN,
        ]);
    }

    public function test_user_can_upload_jpeg_avatar_reencoded_to_256_square_with_metadata_stripped(): void
    {
        Storage::fake('private');
        $user = User::factory()->create(['role' => 'purchasing']);

        $upload = $this->makeGdImageUpload('portrait.jpg', 420, 260, 'jpeg', 'SECRET_EXIF_GPS_MARKER');

        $response = $this->actingAs($user)
            ->postJson(route('profile.avatar.store'), ['avatar' => $upload]);

        $response->assertOk()
            ->assertJsonPath('redirect', route('profile.edit', [], false));

        $user->refresh();
        $this->assertTrue($user->hasAvatar());
        $this->assertStringStartsWith('avatars/'.$user->id.'/', (string) $user->avatar_path);
        Storage::disk('private')->assertExists($user->avatar_path);

        $storedFullPath = Storage::disk('private')->path($user->avatar_path);
        $dimensions = getimagesize($storedFullPath);
        $this->assertSame(ProfileAvatarService::TARGET_SIZE, $dimensions[0]);
        $this->assertSame(ProfileAvatarService::TARGET_SIZE, $dimensions[1]);
        $this->assertSame('image/jpeg', $dimensions['mime']);

        $storedBytes = (string) file_get_contents($storedFullPath);
        $this->assertStringNotContainsString('SECRET_EXIF_GPS_MARKER', $storedBytes);

        $inspection = FileInspection::find($user->avatar_file_inspection_id);
        $this->assertNotNull($inspection);
        $this->assertSame(FileInspection::STATUS_VALIDATED, $inspection->status);
        $this->assertSame('profile_avatar', $inspection->profile);
        $this->assertSame(hash_file('sha256', $storedFullPath), $inspection->sha256);
    }

    public function test_user_can_upload_png_replace_and_remove_avatar_without_orphan_files(): void
    {
        Storage::fake('private');
        $user = User::factory()->create(['role' => 'finance']);

        $firstUpload = $this->makeGdImageUpload('first.png', 300, 300, 'png');
        $this->actingAs($user)
            ->post(route('profile.avatar.store'), ['avatar' => $firstUpload])
            ->assertRedirect(route('profile.edit'));

        $user->refresh();
        $firstPath = $user->avatar_path;
        $firstInspectionId = $user->avatar_file_inspection_id;
        Storage::disk('private')->assertExists($firstPath);

        $secondUpload = $this->makeGdImageUpload('second.jpg', 320, 240, 'jpeg');
        $this->actingAs($user)
            ->post(route('profile.avatar.store'), ['avatar' => $secondUpload])
            ->assertRedirect(route('profile.edit'));

        $user->refresh();
        $secondPath = $user->avatar_path;
        $secondInspectionId = $user->avatar_file_inspection_id;
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('private')->assertMissing($firstPath);
        Storage::disk('private')->assertExists($secondPath);
        $this->assertDatabaseMissing('file_inspections', ['id' => $firstInspectionId]);

        $this->actingAs($user)
            ->deleteJson(route('profile.avatar.destroy'))
            ->assertOk()
            ->assertJsonPath('avatar_url', null);

        $user->refresh();
        $this->assertFalse($user->hasAvatar());
        $this->assertNull($user->avatar_path);
        $this->assertNull($user->avatar_file_inspection_id);
        Storage::disk('private')->assertMissing($secondPath);
        $this->assertDatabaseMissing('file_inspections', ['id' => $secondInspectionId]);

        // Second remove is safely idempotent
        $this->actingAs($user)
            ->deleteJson(route('profile.avatar.destroy'))
            ->assertOk();
    }

    public function test_invalid_svg_polyglot_and_oversized_avatar_uploads_are_rejected(): void
    {
        Storage::fake('private');
        $user = User::factory()->create(['role' => 'purchasing']);

        $svgFile = UploadedFile::fake()->createWithContent(
            'xss.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
        );
        $this->actingAs($user)
            ->postJson(route('profile.avatar.store'), ['avatar' => $svgFile])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['avatar']);

        $fakeJpg = UploadedFile::fake()->createWithContent('shell.jpg', '<?php echo "nope"; ?>');
        $this->actingAs($user)
            ->postJson(route('profile.avatar.store'), ['avatar' => $fakeJpg])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['avatar']);

        $tooLarge = UploadedFile::fake()->create('huge.jpg', 2500, 'image/jpeg');
        $this->actingAs($user)
            ->postJson(route('profile.avatar.store'), ['avatar' => $tooLarge])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['avatar']);

        $this->assertFalse($user->refresh()->hasAvatar());
    }

    public function test_self_avatar_endpoint_returns_revalidated_headers_etag_304_and_rejects_tampered_disk_file(): void
    {
        Storage::fake('private');
        $user = User::factory()->create(['role' => 'purchasing']);

        $upload = $this->makeGdImageUpload('me.png', 200, 200, 'png');
        $this->actingAs($user)->post(route('profile.avatar.store'), ['avatar' => $upload])->assertRedirect();

        $response = $this->actingAs($user)->get(route('profile.avatar.show'));
        $response->assertOk();
        $this->assertSame('image/png', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertSame('same-origin', $response->headers->get('Cross-Origin-Resource-Policy'));
        $this->assertSame("default-src 'none'; frame-ancestors 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertSame('DENY', $response->headers->get('X-Frame-Options'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertSame('noindex, nofollow', $response->headers->get('X-Robots-Tag'));

        $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringNotContainsString('public', $cacheControl);

        $etag = (string) $response->headers->get('ETag');
        $this->assertNotSame('', $etag);

        $this->actingAs($user)
            ->withHeaders(['If-None-Match' => $etag])
            ->get(route('profile.avatar.show'))
            ->assertStatus(304);

        // Tamper with stored file on disk -> integrity check rejects with 404
        $user->refresh();
        Storage::disk('private')->put($user->avatar_path, 'tampered-bytes');
        $this->actingAs($user)->get(route('profile.avatar.show'))->assertNotFound();
    }

    public function test_peer_avatar_enforces_hashids_shared_conversation_authorization_and_zero_idor(): void
    {
        Storage::fake('private');

        $purchasingOwner = User::factory()->create(['name' => 'Buyer Owner', 'role' => 'purchasing']);
        $purchasingInternalOnly = User::factory()->create(['name' => 'Buyer Auditor', 'role' => 'purchasing']);
        $financeUser = User::factory()->create(['name' => 'Finance Staff', 'role' => 'finance']);
        $supplierA = $this->createImportSupplier('Supplier A', 'PT Alpha Global');
        $supplierB = $this->createImportSupplier('Supplier B', 'PT Beta Global');
        $supplierCNoAvatar = $this->createImportSupplier('Supplier C', 'PT Gamma Global');

        foreach ([$purchasingOwner, $purchasingInternalOnly, $supplierA, $supplierB] as $u) {
            $this->actingAs($u)
                ->post(route('profile.avatar.store'), ['avatar' => $this->makeGdImageUpload('u.jpg', 200, 200)])
                ->assertRedirect();
            $u->refresh();
        }

        $conversation = $this->createConversationBetween($purchasingOwner, $supplierA);

        // Add internal buyer participant who ONLY posts an internal note
        ConversationParticipant::create([
            'conversation_id' => $conversation->id,
            'user_id' => $purchasingInternalOnly->id,
            'side' => 'BUYER',
            'role' => 'COLLABORATOR',
            'can_decide' => false,
        ]);
        Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $purchasingInternalOnly->id,
            'body' => 'Internal pricing review note',
            'type' => 'text',
            'visibility' => 'internal',
        ]);

        // Guest redirected to login
        auth()->logout();
        $this->get(route('users.avatar.show', $supplierA))->assertRedirect(route('login'));

        // Raw numeric user ID rejected by HasHashids / DecodeHashids with 404
        $this->actingAs($purchasingOwner)
            ->get('/users/'.$supplierA->id.'/avatar')
            ->assertNotFound();

        // Active conversation counterparties can view each other
        $this->actingAs($purchasingOwner)
            ->get(route('users.avatar.show', $supplierA))
            ->assertOk();
        $this->actingAs($supplierA)
            ->get(route('users.avatar.show', $purchasingOwner))
            ->assertOk();

        // Purchasing owner can view internal co-participant in same conversation
        $this->actingAs($purchasingOwner)
            ->get(route('users.avatar.show', $purchasingInternalOnly))
            ->assertOk();

        // Supplier A CANNOT view internal-only buyer who never posted externally
        $this->actingAs($supplierA)
            ->get(route('users.avatar.show', $purchasingInternalOnly))
            ->assertForbidden();

        // Supplier A CANNOT view Supplier B (with avatar) or Supplier C (without avatar -> still 403, no existence oracle)
        $this->actingAs($supplierA)
            ->get(route('users.avatar.show', $supplierB))
            ->assertForbidden();
        $this->actingAs($supplierA)
            ->get(route('users.avatar.show', $supplierCNoAvatar))
            ->assertForbidden();

        // Purchasing CANNOT view Supplier B (no shared conversation)
        $this->actingAs($purchasingOwner)
            ->get(route('users.avatar.show', $supplierB))
            ->assertForbidden();

        // Non-chat role CANNOT view other users' avatars
        $this->actingAs($financeUser)
            ->get(route('users.avatar.show', $purchasingOwner))
            ->assertForbidden();
    }

    public function test_chat_drawer_endpoints_expose_relative_peer_avatar_urls(): void
    {
        Storage::fake('private');

        $purchasing = User::factory()->create(['name' => 'Buyer Chat', 'role' => 'purchasing']);
        $supplier = $this->createImportSupplier('Supplier Chat', 'PT Delta Components');

        $this->actingAs($supplier)
            ->post(route('profile.avatar.store'), ['avatar' => $this->makeGdImageUpload('sup.png', 180, 180, 'png')])
            ->assertRedirect();
        $supplier->refresh();

        $conversation = $this->createConversationBetween($purchasing, $supplier);
        Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $supplier->id,
            'body' => 'Hello from supplier',
            'type' => 'text',
            'visibility' => 'external',
        ]);
        Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $purchasing->id,
            'body' => 'System status notice',
            'type' => 'system',
            'visibility' => 'external',
        ]);

        $expectedUrl = $supplier->avatarUrlForPeer($purchasing);
        $this->assertNotNull($expectedUrl);
        $this->assertStringStartsWith('/users/'.$supplier->getRouteKey().'/avatar', $expectedUrl);

        $this->actingAs($purchasing)
            ->getJson(route('conversations.drawer.index'))
            ->assertOk()
            ->assertJsonPath('conversations.0.partner_avatar_url', $expectedUrl);

        $drawerShow = $this->actingAs($purchasing)
            ->getJson(route('conversations.drawer.show', $conversation))
            ->assertOk();

        $drawerShow->assertJsonPath('conversation.partner_avatar_url', $expectedUrl);
        $messages = $drawerShow->json('messages');
        $this->assertSame($expectedUrl, $messages[0]['sender_avatar_url']);
        $this->assertSame($expectedUrl, $messages[0]['sender']['avatar_url']);
        $this->assertNull($messages[1]['sender_avatar_url']);
    }

    public function test_pixel_bomb_extension_mismatch_corrupt_image_and_mass_assignment_are_blocked(): void
    {
        Storage::fake('private');
        $user = User::factory()->create(['role' => 'purchasing']);

        // 1. Decompression bomb: 3600x3600 = 12,960,000 pixels (> 12 MP cap) in a tiny PNG header
        // Craft a minimal valid PNG signature + IHDR chunk claiming 3600x3600 (passes getimagesize, rejected before GD alloc)
        $ihdrData = pack('NNCCCCC', 3600, 3600, 8, 2, 0, 0, 0);
        $ihdrChunk = pack('N', strlen($ihdrData)).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
        $iendChunk = pack('N', 0).'IEND'.pack('N', crc32('IEND'));
        $bombPng = UploadedFile::fake()->createWithContent('bomb.png', "\x89PNG\r\n\x1A\n".$ihdrChunk.$iendChunk);

        $this->actingAs($user)
            ->postJson(route('profile.avatar.store'), ['avatar' => $bombPng])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['avatar']);

        // 2. Valid PNG disguised with .jpg extension -> rejected by FileInspectionService MIME/ext match
        $disguisedPng = $this->makeGdImageUpload('disguised.jpg', 120, 120, 'png');
        $this->actingAs($user)
            ->postJson(route('profile.avatar.store'), ['avatar' => $disguisedPng])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['avatar']);

        // 3. Truncated/corrupt PNG with valid 100x100 IHDR -> clean 422 without 500 error
        $smallIhdr = pack('NNCCCCC', 100, 100, 8, 2, 0, 0, 0);
        $smallChunk = pack('N', strlen($smallIhdr)).'IHDR'.$smallIhdr.pack('N', crc32('IHDR'.$smallIhdr));
        $corruptPng = UploadedFile::fake()->createWithContent('corrupt.png', "\x89PNG\r\n\x1A\n".$smallChunk.'not-idat');
        $this->actingAs($user)
            ->postJson(route('profile.avatar.store'), ['avatar' => $corruptPng])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['avatar']);

        // 4. Mass-assignment attempt via PATCH /profile cannot alter avatar columns
        $this->actingAs($user)
            ->patch(route('profile.update'), [
                'name' => 'Updated Safe Name',
                'avatar_path' => 'avatars/999/injected.png',
                'avatar_file_inspection_id' => 99999,
            ])
            ->assertRedirect(route('profile.edit'));

        $user->refresh();
        $this->assertSame('Updated Safe Name', $user->name);
        $this->assertNull($user->avatar_path);
        $this->assertNull($user->avatar_file_inspection_id);
        $this->assertFalse($user->hasAvatar());
    }

    public function test_system_message_sender_local_only_supplier_suspended_and_must_change_password_boundaries(): void
    {
        Storage::fake('private');

        $purchasingOwner = User::factory()->create(['name' => 'Buyer Primary', 'role' => 'purchasing']);
        $internalSystemTrigger = User::factory()->create(['name' => 'Internal Approver', 'role' => 'purchasing']);
        $importSupplier = $this->createImportSupplier('Import Sup', 'PT Import Precision');

        $localOnlySupplier = User::factory()->create(['name' => 'Local Sup', 'role' => 'supplier']);
        $localOnlySupplier->supplierScopes()->delete();
        $localOnlySupplier->supplierScopes()->firstOrCreate(['scope' => 'local']);

        foreach ([$purchasingOwner, $internalSystemTrigger, $importSupplier] as $u) {
            $this->actingAs($u)
                ->post(route('profile.avatar.store'), ['avatar' => $this->makeGdImageUpload('ok.jpg', 160, 160)])
                ->assertRedirect();
            $u->refresh();
        }

        $conversation = $this->createConversationBetween($purchasingOwner, $importSupplier);

        // Internal user triggers an external SYSTEM message only (never posted a non-system external message)
        Message::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $internalSystemTrigger->id,
            'body' => 'Offer approved by management',
            'type' => 'system',
            'visibility' => 'external',
        ]);

        // Supplier must NOT be able to view the internal system-message trigger's avatar
        $this->actingAs($importSupplier)
            ->get(route('users.avatar.show', $internalSystemTrigger))
            ->assertForbidden();

        // Local-only supplier must NOT be able to view import chat participant's avatar
        $this->actingAs($localOnlySupplier)
            ->withSession(['supplier_context' => 'local'])
            ->get(route('users.avatar.show', $purchasingOwner))
            ->assertForbidden();

        // must_change_password = true: read-only self avatar allowed (for topbar on /profile/security), mutations & peer blocked
        $importSupplier->forceFill(['must_change_password' => true])->save();
        $this->actingAs($importSupplier)
            ->get(route('profile.avatar.show'))
            ->assertOk();
        $this->actingAs($importSupplier)
            ->postJson(route('profile.avatar.store'), ['avatar' => $this->makeGdImageUpload('new.jpg', 120, 120)])
            ->assertForbidden();
        $this->actingAs($importSupplier)
            ->deleteJson(route('profile.avatar.destroy'))
            ->assertForbidden();
        $this->actingAs($importSupplier)
            ->get(route('users.avatar.show', $purchasingOwner))
            ->assertRedirect(route('profile.security'));

        // Suspended account is evicted to login / rejected everywhere
        $importSupplier->forceFill(['must_change_password' => false, 'is_active' => false])->save();
        $this->actingAs($importSupplier)->get(route('profile.avatar.show'))->assertRedirect(route('login'));
        $this->actingAs($importSupplier)->get(route('users.avatar.show', $purchasingOwner))->assertRedirect(route('login'));
        $this->actingAs($importSupplier)->deleteJson(route('profile.avatar.destroy'))->assertStatus(401);
    }

    public function test_avatar_upload_succeeds_when_get_real_path_returns_false_and_rejects_excessive_dimensions(): void
    {
        Storage::fake('private');
        $user = User::factory()->create(['role' => 'purchasing']);

        // Simulate Windows C:\Windows\Temp where is_file()/is_readable() succeed but realpath()/getRealPath() return false
        $img = imagecreatetruecolor(200, 200);
        $bg = imagecolorallocate($img, 16, 128, 192);
        imagefilledrectangle($img, 0, 0, 200, 200, $bg);
        $tmp = tempnam(sys_get_temp_dir(), 'avatar_no_realpath_');
        imagejpeg($img, $tmp, 90);
        unset($img);

        $noRealPathUpload = new class($tmp, 'windows_temp.jpg', 'image/jpeg', null, true) extends UploadedFile
        {
            public function getRealPath(): string|false
            {
                return false;
            }
        };

        $this->actingAs($user)
            ->postJson(route('profile.avatar.store'), ['avatar' => $noRealPathUpload])
            ->assertOk()
            ->assertJsonPath('redirect', route('profile.edit', [], false));

        $user->refresh();
        $this->assertTrue($user->hasAvatar());
        Storage::disk('private')->assertExists($user->avatar_path);

        // Image wider than MAX_SOURCE_DIMENSION (4096) is still rejected cleanly with 422
        $ihdrData = pack('NNCCCCC', ProfileAvatarService::MAX_SOURCE_DIMENSION + 1, 100, 8, 2, 0, 0, 0);
        $ihdrChunk = pack('N', strlen($ihdrData)).'IHDR'.$ihdrData.pack('N', crc32('IHDR'.$ihdrData));
        $iendChunk = pack('N', 0).'IEND'.pack('N', crc32('IEND'));
        $tooWidePng = UploadedFile::fake()->createWithContent('too-wide.png', "\x89PNG\r\n\x1A\n".$ihdrChunk.$iendChunk);

        $this->actingAs($user)
            ->postJson(route('profile.avatar.store'), ['avatar' => $tooWidePng])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['avatar']);
    }

    public function test_profile_page_renders_avatar_crop_dialog_and_component(): void
    {
        Storage::fake('private');
        $user = User::factory()->create(['role' => 'purchasing']);

        $responseWithoutAvatar = $this->actingAs($user)
            ->get(route('profile.edit'))
            ->assertOk();

        $responseWithoutAvatar->assertSee('profileAvatarForm(', false);
        $responseWithoutAvatar->assertSee('id="profile-avatar-crop-dialog"', false);
        $responseWithoutAvatar->assertSee('closedby="closerequest"', false);
        $responseWithoutAvatar->assertSee('id="profile-avatar-lightbox-dialog"', false);
        $responseWithoutAvatar->assertSee('data-profile-avatar-lightbox-edit', false);
        $responseWithoutAvatar->assertSee('aria-valuetext', false);
        $responseWithoutAvatar->assertSee('panBy(', false);
        $responseWithoutAvatar->assertSee('x-ref="avatarForm"', false);
        $responseWithoutAvatar->assertSee(__('profile.avatar_crop_apply'), false);
        $responseWithoutAvatar->assertDontSee('Adjust Crop', false);
        $responseWithoutAvatar->assertDontSee('Upload Photo', false);
        $responseWithoutAvatar->assertDontSee('data-profile-identity-avatar-trigger', false);

        $this->actingAs($user)
            ->postJson(route('profile.avatar.store'), ['avatar' => $this->makeGdImageUpload('has-avatar.jpg', 200, 200)])
            ->assertOk();

        $user->refresh();
        $responseWithAvatar = $this->actingAs($user)
            ->get(route('profile.edit'))
            ->assertOk();

        $responseWithAvatar->assertSee('data-profile-identity-avatar-trigger', false);
        $responseWithAvatar->assertSee('id="profile-avatar-lightbox-dialog"', false);
        $responseWithAvatar->assertSee('data-profile-avatar-lightbox-edit', false);
    }

    public function test_uploading_precrop_transparent_png_preserves_alpha_at_target_size(): void
    {
        Storage::fake('private');
        $user = User::factory()->create(['role' => 'purchasing']);

        $img = imagecreatetruecolor(512, 512);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        $transparent = imagecolorallocatealpha($img, 0, 0, 0, 127);
        $opaque = imagecolorallocatealpha($img, 31, 95, 166, 0);
        imagefilledrectangle($img, 0, 0, 511, 511, $transparent);
        imagefilledellipse($img, 256, 256, 400, 400, $opaque);

        $tmp = tempnam(sys_get_temp_dir(), 'avatar_crop_png_');
        imagepng($img, $tmp);
        unset($img);

        $upload = new UploadedFile($tmp, 'cropped-avatar.png', 'image/png', null, true);

        $this->actingAs($user)
            ->postJson(route('profile.avatar.store'), ['avatar' => $upload])
            ->assertOk()
            ->assertJsonPath('redirect', route('profile.edit', [], false));

        $user->refresh();
        $storedBytes = Storage::disk('private')->get($user->avatar_path);
        $decoded = imagecreatefromstring($storedBytes);
        $this->assertNotFalse($decoded);
        $this->assertSame(ProfileAvatarService::TARGET_SIZE, imagesx($decoded));
        $this->assertSame(ProfileAvatarService::TARGET_SIZE, imagesy($decoded));

        $corner = imagecolorat($decoded, 0, 0);
        $center = imagecolorat($decoded, 128, 128);
        $this->assertSame(127, ($corner >> 24) & 0x7F);
        $this->assertSame(0, ($center >> 24) & 0x7F);
        unset($decoded);
    }

    public function test_avatar_status_flash_renders_single_localized_success_toast(): void
    {
        $user = User::factory()->create(['role' => 'purchasing']);

        foreach (['avatar-updated' => 'profile.avatar_updated', 'avatar-removed' => 'profile.avatar_removed'] as $status => $langKey) {
            $response = $this->actingAs($user)
                ->withSession(['status' => $status])
                ->get(route('profile.edit'))
                ->assertOk();

            $response->assertSee('data-adasi-flash data-type="success"', false);
            $response->assertSee('data-message="'.e(__($langKey)).'"', false);
            $response->assertDontSee('data-message="'.$status.'"', false);
            $response->assertDontSee('avatarFeedback', false);
            $response->assertDontSee('window.AdasiToast?.success?.(avatarFeedback)', false);
        }
    }
}
