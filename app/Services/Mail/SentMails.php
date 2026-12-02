<?php

namespace App\Services\Mail;

use App\Enums\EmailSkipReason;
use App\Enums\EmailSource;
use App\Enums\Locale;
use App\Enums\OutboundMailStatus;
use App\Models\Email;
use App\Models\Mailbox;
use App\Models\OutboundMail;
use Illuminate\Support\Str;

/**
 * A mail Howy sent, as an email of the mailbox. It is stored as it goes out,
 * from the mail log; fetched from Gmail later (an import), it is recognised
 * by its Gmail id and stays the one email it is.
 *
 * Its words are the mail's text part: the HTML is a frame for mail clients,
 * and says nothing more. The links under it are for whoever got the mail, so
 * they are left out.
 */
class SentMails
{
    /** Where the mail's own words end and what comes under every answer starts. */
    private const array TAIL = ['Sources:', 'Was this valuable?', 'Is something not right, or do you know more? Just reply to this email.', '-- '];

    public function store(OutboundMail $mail): ?Email
    {
        $mailbox = $mail->mailbox;

        if ($mailbox === null || $mail->provider_message_id === null || $mail->status !== OutboundMailStatus::Sent) {
            return null;
        }

        $email = Email::query()->firstOrNew([
            'mailbox_id' => $mailbox->id,
            'provider_message_id' => $mail->provider_message_id,
        ]);

        // Fetched from Gmail before: only whose mail it is was missing.
        if (! $email->exists) {
            $email->fill([
                'provider_thread_id' => $mail->provider_thread_id ?? $mail->provider_message_id,
                'message_id_header' => $mail->message_id_header,
                'in_reply_to' => $mail->headers['In-Reply-To'] ?? null,
                'headers' => array_map(fn (string $name, string $value): array => ['name' => $name, 'value' => $value], array_keys($mail->headers ?? []), array_values($mail->headers ?? [])),
                'subject' => $mail->subject,
                'from_email' => $mailbox->email_address,
                'to' => $this->addresses([$mail->recipient]),
                'cc' => $this->addresses($mail->cc ?? []),
                'sent_at' => $mail->sent_at,
                'received_at' => $mail->sent_at,
                'body_text' => $mail->text,
                'body_html' => $mail->html,
                'has_attachments' => false,
                'source' => EmailSource::Sent,
            ]);
            $email->skip_reason = EmailSkipReason::OwnMail;
        }

        $this->mark($email, $mail);
        $email->save();

        return $email;
    }

    /**
     * The mail Howy sent that Gmail knows by this id.
     */
    public function find(Mailbox $mailbox, string $providerMessageId): ?OutboundMail
    {
        return OutboundMail::query()
            ->where('mailbox_id', $mailbox->id)
            ->where('provider_message_id', $providerMessageId)
            ->first();
    }

    /**
     * Howy's own: linked to the log, in the words of its text part.
     */
    public function mark(Email $email, OutboundMail $mail): void
    {
        $text = $this->words($mail);

        $email->sent_mail_id = $mail->id;
        $email->fill([
            'snippet' => Str::limit(Str::squish($text), 200, ''),
            'content_html' => null,
            'content_text' => $text,
            'quotes' => [],
            'content_hash' => MailFingerprints::hash($text),
        ]);
    }

    /**
     * What the mail says, and apart from it what stands under every answer:
     * sources, the question whether it helped, the signature.
     *
     * @return array{0: string, 1: string|null}
     */
    public function parts(string $text): array
    {
        $tail = [];

        foreach (self::TAIL as $line) {
            foreach (Locale::cases() as $locale) {
                $tail[] = trim((string) __($line, [], $locale->value));
            }
        }

        $lines = explode("\n", $text);

        foreach ($lines as $index => $line) {
            if ($index > 0 && in_array(trim($line), $tail, true)) {
                return [trim(implode("\n", array_slice($lines, 0, $index))), trim(implode("\n", array_slice($lines, $index)))];
            }
        }

        return [trim($text), null];
    }

    /**
     * Its text, without the links that are only for whoever got it.
     */
    private function words(OutboundMail $mail): string
    {
        return trim((string) preg_replace('#:?[ \t]*https?://[^\s<>]+/m/[^\s<>]+#', '', str_replace("\r\n", "\n", $mail->text)));
    }

    /**
     * @param  list<string>  $addresses
     * @return list<array{name: null, email: string}>
     */
    private function addresses(array $addresses): array
    {
        return array_map(fn (string $address): array => ['name' => null, 'email' => $address], $addresses);
    }
}
