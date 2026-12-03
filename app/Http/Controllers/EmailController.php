<?php

namespace App\Http\Controllers;

use App\Enums\AttachmentDecision;
use App\Enums\DocumentFormat;
use App\Facades\Tenancy;
use App\Models\Email;
use App\Services\Inbox\RunSheet;
use App\Services\Knowledge\Entities\EntityAwareness;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Mail\EmailContentExtractor;
use App\Services\Mail\Interpretation\InterpretationPresenter;
use App\Services\Mail\MailAttachments;
use App\Services\Mail\MailNovelty;
use App\Services\Mail\SentMails;
use App\Services\Runs\ThreadRuns;
use App\Support\FileName;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class EmailController extends Controller
{
    /**
     * Show an email within its whole conversation, oldest message first, with
     * what Howy did in between.
     *
     * Typed binding, so another account's email 404s through the tenant scope.
     */
    public function show(Request $request, Email $email, InterpretationPresenter $presenter, MailNovelty $novelty, MailAttachments $attachments, ThreadRuns $runs, SentMails $sentMails, EmailContentExtractor $extractor, EntityLinks $entities, RunSheet $sheet): Response
    {
        $thread = Email::query()
            ->with(['entityLinks.entity.type', 'readRun', 'mailbox', 'sentMail', 'outboundMail', 'attachmentDecisions.documentVersion.document', 'attachmentDecisions.documentVersion.currentRun.steps'])
            ->where('mailbox_id', $email->mailbox_id)
            ->where('provider_thread_id', $email->provider_thread_id)
            ->oldest('received_at')
            ->oldest('id')
            ->get();

        $oldest = $thread->first();
        $runsByEmail = $runs->runs($thread);
        $feedbackByEmail = $runs->feedback($thread);
        // Howy's own are shown in their words.
        $layouts = $thread->mapWithKeys(fn (Email $item): array => [$item->id => $item->sent_mail_id === null ? $extractor->layout($item->body_html) : null])->all();

        $participants = $thread
            ->map(fn (Email $item): ?string => $item->senderName())
            ->filter()
            ->unique()
            ->values();

        return Inertia::render('emails/show', [
            'currentId' => $email->id,
            // Only the account's admins decide what goes into the knowledge base.
            'canReview' => $request->user()->isAdminOf(Tenancy::account()),
            'subject' => $oldest->subject ?? $email->subject,
            'mailbox' => $email->mailbox?->email_address,
            'participants' => $participants,
            // What any of its mails is about.
            'entities' => $entities->chips($thread->flatMap(fn (Email $item): Collection => $item->entityLinks)->unique('entity_id')),
            'entityAwareness' => EntityAwareness::enabled(),
            'messages' => $thread->map(fn (Email $item): array => [
                'id' => $item->id,
                'fromName' => $item->from_name,
                'fromEmail' => $item->from_email,
                'to' => $item->to ?? [],
                'cc' => $item->cc ?? [],
                'receivedAt' => $item->received_at?->toIso8601String(),
                'contentHtml' => $this->embed($item, $item->content_html),
                // As its sender laid it out, for a frame of its own.
                'contentLayout' => $this->embed($item, $layouts[$item->id]),
                // Mail without HTML, or stored before extraction existed.
                ...$this->text($item, $sentMails),
                // Sent by Howy, from the mailbox.
                'isHowy' => $item->sent_mail_id !== null,
                'awaitsReading' => $item->awaitsReading(),
                'leftAlone' => $presenter->leftAlone($item),
                'runs' => $runsByEmail[$item->id] ?? [],
                'feedback' => $feedbackByEmail[$item->id] ?? [],
                // A reply to one of Howy's own mails says to which, unless
                // that stands in the thread itself.
                'repliesTo' => $item->outboundMail !== null && ! $thread->contains('sent_mail_id', $item->outbound_mail_id) ? [
                    'kind' => $item->outboundMail->kind->value,
                    'label' => $item->outboundMail->kind->label(),
                    'sentAt' => $item->outboundMail->sent_at?->toIso8601String(),
                ] : null,
                'excerpt' => Str::limit(Str::squish($item->content_text ?? $item->snippet ?? ''), 160),
                'attachments' => $this->attachments($item, $attachments, $layouts[$item->id]),
                'quotes' => array_map(
                    fn (array $quote): array => [
                        'name' => $quote['name'] ?? $quote['email'],
                        'date' => $quote['date'],
                        'dateText' => $quote['date_text'],
                        'text' => $quote['text'],
                        'messageId' => $novelty->quotedEmail($quote, $item, $thread)?->id,
                    ],
                    $item->quotes ?? [],
                ),
            ])->values(),
            // Names in it that wait to be placed, once each.
            'unplaced' => collect($runsByEmail)->flatten(1)->flatMap(fn (array $run): array => $run['claims']['unplaced'] ?? [])->unique('name')->values()->all(),
            // Everything about one of its runs, in a sheet: `?run=`.
            'sheet' => fn (): ?array => $sheet->of($request, $request->user()->isSuperAdmin()),
        ]);
    }

    /**
     * The mail as it was written, with the images it carries itself in place.
     */
    private function embed(Email $email, ?string $html): ?string
    {
        return $html === null ? null : (string) preg_replace_callback('/<img\b[^>]*\bsrc="cid:([^"]*)"[^>]*>/i', function (array $image) use ($email): string {
            $index = $this->embedded($email)[$this->contentId($image[1])] ?? null;

            return $index === null ? '' : str_replace('cid:'.$image[1], e(route('emails.attachments.show', [$email, $index])), $image[0]);
        }, $html);
    }

    /**
     * Its attachments that have a content id, by that id.
     *
     * @return array<string, int>
     */
    private function embedded(Email $email): array
    {
        $embedded = [];

        foreach ($email->attachments ?? [] as $index => $attachment) {
            if (($attachment['content_id'] ?? null) !== null && $email->canFetch($attachment) && str_starts_with($attachment['mime_type'], 'image/')) {
                $embedded[$attachment['content_id']] = $index;
            }
        }

        return $embedded;
    }

    private function contentId(string $source): string
    {
        return rawurldecode(html_entity_decode($source, ENT_QUOTES | ENT_HTML5));
    }

    /**
     * The text of a mail without HTML, and for Howy's own, apart from it, what
     * stands under every answer.
     *
     * @return array{contentText: string|null, contentTail: string|null}
     */
    private function text(Email $email, SentMails $sentMails): array
    {
        $text = $email->content_text ?? $email->body_text;

        if ($email->sent_mail_id === null || $text === null) {
            return ['contentText' => $text, 'contentTail' => null];
        }

        [$words, $tail] = $sentMails->parts($text);

        return ['contentText' => $words, 'contentTail' => $tail];
    }

    /**
     * Each attachment with what became of it: the document it is, or why it
     * was left out.
     *
     * @return list<array<string, mixed>>
     */
    private function attachments(Email $email, MailAttachments $attachments, ?string $layout): array
    {
        $decisions = $attachments->decisions($email);
        preg_match_all('/\bsrc="cid:([^"]*)"/i', $layout ?? (string) $email->content_html, $sources);
        $shown = array_intersect_key($this->embedded($email), array_flip(array_map($this->contentId(...), $sources[1])));

        // What stands in the mail itself is not listed under it as well.
        $listed = array_diff_key($email->attachments ?? [], array_flip($shown));

        return array_map(function (array $attachment, int $index) use ($email, $decisions): array {
            $decision = $decisions[$index] ?? null;
            $version = $decision?->documentVersion;

            return [
                'index' => $index,
                'filename' => FileName::clean($attachment['filename']),
                'size' => $attachment['size'],
                'canFetch' => $email->canFetch($attachment),
                'canView' => DocumentFormat::detect($attachment['filename'], $attachment['mime_type'])?->opensInline() === true,
                'decision' => $decision?->standing()?->value,
                'reason' => $decision?->reason,
                'canAdd' => $version === null
                    ? $decision?->decision === null || in_array($decision->decision, [AttachmentDecision::Ignored, AttachmentDecision::Decorative, AttachmentDecision::Failed], true)
                    // Kept out, and looked at once more.
                    : $version->isRejected() && $email->canFetch($attachment),
                'document' => $version === null ? null : [
                    'id' => $version->document_id,
                    'title' => $version->document->title,
                    'versionNumber' => $version->version_number,
                    'status' => $version->displayStatus()->value,
                    // Who kept it out, or why Howy did.
                    'keptOut' => $version->keptOut(),
                    // What to look out for while someone still decides on it.
                    'misfit' => $version->isApproved() ? null : $version->misfit(),
                ],
            ];
        }, $listed, array_keys($listed));
    }
}
