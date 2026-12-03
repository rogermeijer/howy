<?php

namespace App\Services\Mail;

use App\Enums\AttachmentDecision;
use App\Enums\DocumentFormat;
use App\Enums\DocumentType;
use App\Enums\Locale;
use App\Enums\RunTrigger;
use App\Facades\Tenancy;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\EmailAttachment;
use App\Models\Run;
use App\Models\User;
use App\Services\Gmail\GmailClient;
use App\Services\Knowledge\DocumentIntake;
use App\Services\Knowledge\IntakeSource;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Throwable;

/**
 * Attachments of a mail on their way into the knowledge base, which holds
 * them as documents like any upload.
 *
 * What cannot be read is set aside without downloading: an unknown format, a
 * file over the limit, an image too small to be more than a logo. The rest is
 * downloaded and hashed. A file the knowledge base already has is never taken
 * in again: this mail becomes one more source of it, so the document links to
 * this conversation too. Only files that are new are put to the classifier,
 * which decides what is knowledge; those go through the document intake and
 * wait for approval like an upload.
 *
 * The decision is kept per attachment (EmailAttachment), apart from the mail,
 * so a mail read again does not decide twice. One that could not be downloaded
 * is tried again. And what a person turned down is put before them once more
 * when someone means it: the mail is written to Howy itself or read again, or
 * an administrator asks for it. Only copied along, it stays out.
 *
 * @phpstan-import-type Attachment from Email
 */
class MailAttachments
{
    public function __construct(private readonly DocumentIntake $intake) {}

    /**
     * Screen, download and recognise every attachment not decided yet.
     *
     * @param  bool  $again  also what was turned down before
     */
    public function prepare(Email $email, bool $again = false): PreparedAttachments
    {
        if (! config('knowledge.attachments.enabled')) {
            return new PreparedAttachments;
        }

        $decided = $this->decisions($email);
        $files = $returning = [];

        foreach ($email->attachments ?? [] as $index => $attachment) {
            $decision = $decided[$index] ?? null;
            $returns = $again && $decision?->documentVersion?->wasTurnedDown() === true;

            if ($decision?->decision !== null && $decision->decision !== AttachmentDecision::Failed && ! $returns) {
                continue;
            }

            $screened = $this->screen($attachment);

            if ($screened !== null) {
                $this->record($email, $index, $attachment, ['decision' => $screened]);

                continue;
            }

            try {
                $file = $this->download($email, $attachment);
            } catch (Throwable $e) {
                report($e);

                // Turned down, it stays so when it cannot be fetched.
                if (! $returns) {
                    $this->record($email, $index, $attachment, ['decision' => AttachmentDecision::Failed, 'reason' => Str::limit($e->getMessage(), 200)]);
                }

                continue;
            }

            // It is not what its name says: nothing to read, and not kept.
            if (DocumentFormat::detect($attachment['filename'], $attachment['mime_type'])?->matches($file) !== true) {
                $this->record($email, $index, $attachment, ['decision' => AttachmentDecision::Unsupported]);
                @unlink($file);

                continue;
            }

            $sha256 = (string) hash_file('sha256', $file);
            $known = DocumentVersion::query()->where('sha256', $sha256)->first();

            if ($known !== null) {
                $this->intake->addSource($known, IntakeSource::mail($email), $attachment['filename']);
                $this->record($email, $index, $attachment, ['sha256' => $sha256, 'decision' => AttachmentDecision::Known, 'reason' => null, 'document_version_id' => $known->id]);

                if ($again && $known->wasTurnedDown()) {
                    $returning[$index] = $file;
                } else {
                    @unlink($file);
                }

                continue;
            }

            // It is known by its text, not by its file.
            if ($returns) {
                $returning[$index] = $file;

                continue;
            }

            $this->record($email, $index, $attachment, ['sha256' => $sha256, 'decision' => null, 'reason' => null]);
            $files[$index] = $file;
        }

        return new PreparedAttachments($files, $returning);
    }

    /**
     * What was decided about each attachment, by its place in the mail's list.
     *
     * @return array<int, EmailAttachment>
     */
    public function decisions(Email $email): array
    {
        $rows = $email->attachmentDecisions()->with('documentVersion.document')->get();
        $found = [];

        foreach ($email->attachments ?? [] as $index => $attachment) {
            $part = $attachment['part_id'] ?? null;
            $row = ($part !== null ? $rows->firstWhere('part_id', $part) : null) ?? $rows->firstWhere('position', $index);

            if ($row !== null) {
                $found[$index] = $row;
            }
        }

        return $found;
    }

    /**
     * The attachments as the classifier sees them: the new ones to decide on,
     * the known ones as context. Addresses in file names are masked.
     */
    public function prompt(Email $email, PreparedAttachments $prepared): ?string
    {
        $lines = [];
        $decisions = $this->decisions($email);

        foreach ($email->attachments ?? [] as $index => $attachment) {
            $version = ($decisions[$index] ?? null)?->documentVersion;
            $format = DocumentFormat::detect($attachment['filename'], $attachment['mime_type']);

            if (! $prepared->has($index) && $version === null) {
                continue;
            }

            $attributes = 'id="A'.($index + 1).'" type="'.($format->value ?? 'file').'" size="'.Number::fileSize($attachment['size']).'"'
                .($version !== null ? ' known="'.e($version->document->title).' v'.$version->version_number.'"' : '');

            $lines[] = "  <attachment {$attributes}>".e($this->mask($attachment['filename'])).'</attachment>';
        }

        return $lines === [] ? null : "<attachments>\n".implode("\n", $lines)."\n</attachments>";
    }

    /**
     * Act on the classifier's verdicts: knowledge goes in as a new document,
     * learned from in a run of its own, the rest is left out with its reason.
     * An attachment without a verdict stays undecided, for an administrator to
     * add by hand. What was turned down before is knowledge to whoever sends
     * it again: that is for a person to judge, not for the classifier.
     *
     * @param  array<mixed>  $verdicts
     */
    public function apply(Email $email, PreparedAttachments $prepared, array $verdicts, ?string $summary, ?string $language, Run $run): void
    {
        // In one transaction, so the pipeline of what goes in starts only
        // once the mail says what its attachments became.
        DB::transaction(fn () => $this->decide($email, $prepared, $verdicts, $summary, $language, $run));
    }

    /**
     * @param  array<mixed>  $verdicts
     */
    private function decide(Email $email, PreparedAttachments $prepared, array $verdicts, ?string $summary, ?string $language, Run $run): void
    {
        foreach ($verdicts as $verdict) {
            $index = is_array($verdict) ? (int) substr((string) ($verdict['id'] ?? ''), 1) - 1 : -1;
            $path = $prepared->path($index);
            $attachment = ($email->attachments ?? [])[$index] ?? null;

            if ($path === null || $attachment === null) {
                continue;
            }

            $reason = trim((string) ($verdict['reason'] ?? '')) ?: null;

            if (($verdict['use'] ?? null) !== 'knowledge') {
                $this->record($email, $index, $attachment, ['decision' => AttachmentDecision::Ignored, 'reason' => $reason, 'run_id' => $run->id]);

                continue;
            }

            $context = implode(' ', array_filter([$summary, $reason]));
            $this->takeIn($email, $index, $attachment, $path, $context !== '' ? $context : null, $language, $run, $reason);
        }

        foreach ($prepared->returning() as $index => $path) {
            $this->takeIn($email, $index, $email->attachments[$index], $path, $summary, $language, $run, again: true);
        }
    }

    /**
     * An administrator adds an attachment by hand: one that was left out or
     * turned down, or came with mail Howy did not read. Its run hangs under
     * the mail's, when the mail was read.
     */
    public function addByHand(Email $email, int $index, ?User $by = null): ?DocumentVersion
    {
        $attachment = ($email->attachments ?? [])[$index] ?? null;

        $format = $attachment === null ? null : DocumentFormat::detect($attachment['filename'], $attachment['mime_type']);

        if ($attachment === null || $format === null) {
            return null;
        }

        $file = $this->download($email, $attachment);
        $read = $email->readRun;

        try {
            if (! $format->matches($file)) {
                $this->record($email, $index, $attachment, ['decision' => AttachmentDecision::Unsupported]);

                return null;
            }

            return DB::transaction(fn (): DocumentVersion => $this->takeIn($email, $index, $attachment, $file, null, $read?->reading?->language, $read, again: true, by: $by));
        } finally {
            @unlink($file);
        }
    }

    /**
     * The mail a version can be fetched from again, that file itself first.
     */
    public function carrier(DocumentVersion $version): ?EmailAttachment
    {
        return EmailAttachment::query()
            ->with('email.mailbox')
            ->where('document_version_id', $version->id)
            ->orderByRaw('sha256 is not distinct from ? desc', [$version->sha256])
            ->orderByDesc('id')
            ->get()
            ->first(fn (EmailAttachment $attachment): bool => $attachment->email->canFetch(($attachment->email->attachments ?? [])[$attachment->position] ?? null));
    }

    /**
     * @param  Attachment  $attachment
     */
    private function takeIn(Email $email, int $index, array $attachment, string $path, ?string $context, ?string $language, ?Run $run, ?string $reason = null, bool $again = false, ?User $by = null): DocumentVersion
    {
        $source = IntakeSource::mail($email, $context, RunTrigger::Attachment, $run, $by);
        $known = $again ? DocumentVersion::query()->where('sha256', (string) hash_file('sha256', $path))->first() : null;
        $returned = $known !== null && $this->intake->takeInAgain($known, $path, $attachment['filename'], $source);

        $version = $returned ? $known : $this->intake->newDocument($path, $attachment['filename'], $source, [
            'type' => DocumentType::Other,
            'is_core' => false,
            'language' => Locale::tryFrom((string) $language) ?? Tenancy::account()->locale,
        ]);

        $this->record($email, $index, $attachment, [
            'sha256' => $version->sha256,
            'decision' => $returned || $version->wasRecentlyCreated ? AttachmentDecision::New : AttachmentDecision::Known,
            'reason' => $reason,
            'document_version_id' => $version->id,
            'run_id' => $run?->id,
        ]);

        return $version;
    }

    /**
     * @param  Attachment  $attachment
     * @param  array<string, mixed>  $values
     */
    private function record(Email $email, int $index, array $attachment, array $values): void
    {
        $row = $this->decisions($email)[$index] ?? new EmailAttachment(['email_id' => $email->id]);

        $row->fill(['position' => $index, 'part_id' => $attachment['part_id'] ?? null, ...$values])->save();
    }

    /**
     * What can be decided without downloading anything.
     *
     * @param  Attachment  $attachment
     */
    private function screen(array $attachment): ?AttachmentDecision
    {
        if (strtolower($attachment['mime_type']) === 'message/rfc822') {
            return AttachmentDecision::Forwarded;
        }

        $format = DocumentFormat::detect($attachment['filename'], $attachment['mime_type']);

        return match (true) {
            $format === null || $attachment['attachment_id'] === null => AttachmentDecision::Unsupported,
            $attachment['size'] > (int) config('knowledge.attachments.max_kilobytes') * 1024 => AttachmentDecision::TooLarge,
            $format->isImage() && $attachment['size'] < (int) config('knowledge.attachments.min_image_bytes') => AttachmentDecision::Decorative,
            default => null,
        };
    }

    /**
     * The file itself, from the mailbox it came in on.
     *
     * @param  Attachment  $attachment
     */
    public function contents(Email $email, array $attachment): string
    {
        $mailbox = $email->mailbox;

        if ($mailbox === null || $attachment['attachment_id'] === null) {
            throw new \RuntimeException((string) __('The mailbox is no longer connected.'));
        }

        return GmailClient::for($mailbox)->attachment($email->provider_message_id, $attachment['attachment_id']);
    }

    /**
     * @param  Attachment  $attachment
     */
    private function download(Email $email, array $attachment): string
    {
        $bytes = $this->contents($email, $attachment);

        $base = (string) tempnam(sys_get_temp_dir(), 'cc-attachment-');
        // Our extension for it, never the one the sender wrote.
        $file = $base.'.'.(DocumentFormat::detect($attachment['filename'], $attachment['mime_type'])?->extension() ?? 'bin');
        file_put_contents($file, $bytes);
        @unlink($base);

        return $file;
    }

    private function mask(string $text): string
    {
        return (string) preg_replace('/[^\s<>@]+@[^\s<>@]+\.[a-z]{2,}/i', '[email]', $text);
    }
}
