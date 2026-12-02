<?php

namespace App\Http\Controllers;

use App\Enums\DocumentFormat;
use App\Exceptions\MailboxNeedsReauthException;
use App\Jobs\Mail\AddAttachmentToKnowledge;
use App\Models\Email;
use App\Services\Mail\MailAttachments;
use App\Support\FileName;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The attachments of a mail: look at one, download it, or add one the
 * classifier left out, a person turned down, or that came with mail Howy did
 * not read, to the knowledge base. Typed binding, so another account's email 404s through the
 * tenant scope.
 */
class EmailAttachmentController extends Controller
{
    /**
     * The file, fetched from the mailbox. Only what is safe to open here (PDF
     * and images) is shown; anything else a sender made up is a download.
     */
    public function show(Request $request, Email $email, int $attachment, MailAttachments $attachments): StreamedResponse
    {
        $file = ($email->attachments ?? [])[$attachment] ?? abort(404);

        try {
            $bytes = $attachments->contents($email, $file);
        } catch (MailboxNeedsReauthException|RequestException|ConnectionException|RuntimeException) {
            $bytes = '';
        }

        abort_if($bytes === '', 404, __('This attachment can no longer be fetched from the mailbox.'));

        $format = DocumentFormat::detect($file['filename'], $file['mime_type']);
        $inline = $format?->opensInline() === true && ! $request->boolean('download');

        return response()->streamDownload(
            fn () => print ($bytes),
            FileName::clean($file['filename']),
            [
                'Content-Type' => $format?->opensInline() === true ? $format->mimeType() : 'application/octet-stream',
                'Content-Length' => (string) strlen($bytes),
                'X-Content-Type-Options' => 'nosniff',
                // An image is only ever an image, also opened by itself.
                ...($format?->isImage() === true ? ['Content-Security-Policy' => "default-src 'none'; sandbox"] : []),
                'Cross-Origin-Resource-Policy' => 'same-origin',
                // Not left behind for whoever uses this browser next.
                'Cache-Control' => 'private, no-store',
            ],
            $inline ? 'inline' : 'attachment',
        );
    }

    public function store(Request $request, Email $email, int $attachment): RedirectResponse
    {
        abort_unless(isset(($email->attachments ?? [])[$attachment]), 404);

        AddAttachmentToKnowledge::dispatch($email->id, $attachment, $request->user()->id);

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':name is being processed. After that it waits for approval.', ['name' => ($email->attachments ?? [])[$attachment]['filename']])]);

        return back();
    }
}
