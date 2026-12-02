<?php

namespace App\Services\Gmail;

use App\Enums\EmailSource;
use App\Jobs\Mail\InterpretEmail;
use App\Models\Email;
use App\Models\Mailbox;
use App\Services\Colleagues\Colleagues;
use App\Services\Mail\EmailContentExtractor;
use App\Services\Mail\Interpretation\EmailEligibility;
use App\Services\Mail\MailFingerprints;
use App\Services\Mail\ReplyRecognizer;
use App\Services\Mail\SentMails;

/**
 * Stores one Gmail message as an Email, idempotently.
 *
 * Push, poll and import all funnel through here, so a message that arrives twice
 * (Pub/Sub redelivers, a poll overlaps a push, someone imports what already came
 * in) updates the same row instead of duplicating it. A new message is queued
 * for interpretation, its sender is kept up with as a colleague, and a reply
 * to one of Howy's own mails is linked to it.
 *
 * @phpstan-import-type Forwarded from GmailMessageParser
 * @phpstan-import-type Quote from Email
 */
class StoreGmailMessage
{
    public function __construct(
        private readonly GmailMessageParser $parser,
        private readonly EmailContentExtractor $extractor,
        private readonly EmailEligibility $eligibility,
        private readonly Colleagues $colleagues,
        private readonly ReplyRecognizer $replies,
        private readonly SentMails $sentMails,
    ) {}

    /**
     * @param  array<string, mixed>  $message  a messages.get resource with format=full
     */
    public function store(Mailbox $mailbox, array $message, EmailSource $source, ?int $importedBy = null): Email
    {
        $attributes = $this->parser->parse($message);
        $forwarded = $attributes['forwarded'];
        unset($attributes['forwarded']);

        $email = Email::query()->firstOrNew([
            'mailbox_id' => $mailbox->id,
            'provider_message_id' => $attributes['provider_message_id'],
        ]);

        $email->fill($attributes);

        $content = $this->extractor->extract($attributes['body_html'], $attributes['body_text']);
        $email->fill([
            ...$content,
            // A mail forwarded as an attachment is history like a quote.
            'quotes' => [...$content['quotes'], ...$this->forwardedQuotes($forwarded)],
            'content_hash' => $content['content_text'] === null ? null : MailFingerprints::hash($content['content_text']),
        ]);

        // One Howy sent stays Howy's, in its own words.
        $sent = $this->sentMails->find($mailbox, $attributes['provider_message_id']);

        if ($sent !== null) {
            $this->sentMails->mark($email, $sent);
        }

        // The inbox groups by thread, so every email needs one. Gmail always
        // sends a threadId; a message without one is a thread of its own.
        $email->provider_thread_id ??= $attributes['provider_message_id'];

        // Keep how a message first arrived: a later import of a pushed message
        // should not rewrite its history.
        if (! $email->exists) {
            $email->source = $source;
            $email->imported_by_user_id = $source === EmailSource::Import ? $importedBy : null;
        }

        $email->save();

        // Before it is read: what follows from the mail may depend on who sent
        // it, and on whether it replies to Howy.
        $this->colleagues->record($email, $mailbox);
        $this->replies->recognise($email, $mailbox);

        // New mail gets read and acted on, once: answered when written to the
        // mailbox, listened to when the mailbox is only copied. Whether it is
        // read is decided here, before any of it goes to a model, and so is
        // what Howy may do with the sender, as it is now that the mail arrives.
        if ($email->wasRecentlyCreated && $source !== EmailSource::Import) {
            $reason = $this->eligibility->skipReason($email, $mailbox);

            if ($reason !== null) {
                $email->forceFill(['skip_reason' => $reason])->save();
            } else {
                InterpretEmail::dispatch(
                    $email->id,
                    mode: $this->eligibility->role($email, $mailbox),
                    access: $this->eligibility->access($email, $mailbox),
                );
            }
        }

        if ($email->received_at !== null
            && ($mailbox->last_message_at === null || $email->received_at->isAfter($mailbox->last_message_at))) {
            $mailbox->forceFill(['last_message_at' => $email->received_at])->save();
        }

        return $email;
    }

    /**
     * Each forwarded mail as a quote, with the history it carries itself.
     *
     * @param  list<Forwarded>  $forwarded
     * @return list<Quote>
     */
    private function forwardedQuotes(array $forwarded): array
    {
        $quotes = [];

        foreach ($forwarded as $mail) {
            $content = $this->extractor->extract($mail['body_html'], $mail['body_text']);

            if ($content['content_text'] !== null) {
                $quotes[] = [
                    'name' => $mail['from_name'],
                    'email' => $mail['from_email'],
                    'date' => $mail['date'],
                    'date_text' => null,
                    'text' => $content['content_text'],
                    'message_id' => $mail['message_id'],
                    'forwarded' => true,
                ];
            }

            $quotes = [...$quotes, ...$content['quotes']];
        }

        return $quotes;
    }

    /**
     * Which of these Gmail ids are already stored for the mailbox.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function existing(Mailbox $mailbox, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<string> */
        return Email::query()
            ->where('mailbox_id', $mailbox->id)
            ->whereIn('provider_message_id', $ids)
            ->pluck('provider_message_id')
            ->all();
    }
}
