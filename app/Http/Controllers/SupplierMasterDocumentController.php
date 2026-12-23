<?php

namespace App\Http\Controllers;

use App\Models\SupplierMasterDocument;
use App\Services\FileSecurity\FileAccessGuard;
use App\Support\Security\InlinePreviewResponse;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class SupplierMasterDocumentController extends Controller
{
    public function show(Request $request, SupplierMasterDocument $document)
    {
        Gate::authorize('view', $document);
        app(FileAccessGuard::class)->assertReadable($document);

        /** @var FilesystemAdapter $disk */
        $disk = Storage::disk('private');
        abort_unless($disk->exists($document->file_path), 404);

        $filename = $document->document_type.'_'.($document->original_filename ?: basename($document->file_path));
        $mimeType = $disk->mimeType($document->file_path) ?: $document->mime_type;

        return InlinePreviewResponse::diskResponse(
            $disk,
            $document->file_path,
            $filename,
            $mimeType,
            $request->boolean('inline')
        );
    }
}
