<?php

namespace App\Services\Gmail;

use App\Models\Email;
use App\Support\FileName;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Turns a Gmail API message resource into Email attributes.
 *
 * Gmail returns headers already decoded to UTF-8, but part bodies come as
 * base64url bytes in whatever charset the sender used, so bodies are decoded
 * and normalised here. Every timestamp leaves this class in UTC.
 *
 * A mail forwarded as an attachment (message/rfc822) is kept apart, with the
 * Message-ID it carries, so it is recognised when Howy read it before.
 *
 * @phpstan-type Forwarded array{message_id: string|null, from_name: string|null, from_email: string|null, subject: string|null, date: string|null, body_text: string|null, body_html: string|null}
 *
 * @phpstan-import-type Attachment from Email
 */
class GmailMessageParser
{
    /**
     * @param  array<string, mixed>  $message  a messages.get resource, format=full or metadata
     * @return array{
     *     provider_message_id: string,
     *     provider_thread_id: string|null,
     *     message_id_header: string|null,
     *     in_reply_to: string|null,
     *     headers: list<array{name: string, value: string}>,
     *     subject: string|null,
     *     from_name: string|null,
     *     from_email: string|null,
     *     to: list<array{name: string|null, email: string}>,
     *     cc: list<array{name: string|null, email: string}>,
     *     sent_at: Carbon|null,
     *     received_at: Carbon|null,
     *     snippet: string|null,
     *     body_text: string|null,
     *     body_html: string|null,
     *     label_ids: list<string>,
     *     attachments: list<Attachment>,
     *     has_attachments: bool,
     *     forwarded: list<Forwarded>,
     * }
     */
    public function parse(array $message): array
    {
        /** @var array<string, mixed> $payload */
        $payload = is_array($message['payload'] ?? null) ? $message['payload'] : [];
        $headers = $this->headers($payload);

        $from = $this->addresses($headers['from'] ?? '')[0] ?? null;

        $text = null;
        $html = null;
        $attachments = [];
        $forwarded = [];
        $this->walk($payload, $text, $html, $attachments, $forwarded);

        $received = isset($message['internalDate']) && is_numeric($message['internalDate'])
            ? Carbon::createFromTimestampMs((int) $message['internalDate'], 'UTC')
            : null;

        /** @var list<string> $labels */
        $labels = is_array($message['labelIds'] ?? null) ? array_values($message['labelIds']) : [];

        return [
            'provider_message_id' => (string) $message['id'],
            'provider_thread_id' => isset($message['threadId']) ? (string) $message['threadId'] : null,
            'message_id_header' => $headers['message-id'] ?? null,
            'in_reply_to' => $headers['in-reply-to'] ?? null,
            'headers' => $this->allHeaders($payload),
            'subject' => $headers['subject'] ?? null,
            'from_name' => $from['name'] ?? null,
            'from_email' => $from['email'] ?? null,
            'to' => $this->addresses($headers['to'] ?? ''),
            'cc' => $this->addresses($headers['cc'] ?? ''),
            'sent_at' => $this->date($headers['date'] ?? null) ?? $received,
            'received_at' => $received,
            'snippet' => isset($message['snippet']) ? html_entity_decode((string) $message['snippet'], ENT_QUOTES | ENT_HTML5) : null,
            'body_text' => $text,
            'body_html' => $html,
            'label_ids' => $labels,
            'attachments' => $attachments,
            'has_attachments' => $attachments !== [],
            'forwarded' => $forwarded,
        ];
    }

    /**
     * Split an address header such as `"Bakker, Tom" <tom@x.nl>, a@b.nl` into
     * name/email pairs, respecting quotes and angle brackets.
     *
     * @return list<array{name: string|null, email: string}>
     */
    public function addresses(string $header): array
    {
        $parts = [];
        $current = '';
        $quoted = false;
        $angled = false;

        foreach (mb_str_split($header) as $char) {
            if ($char === '"') {
                $quoted = ! $quoted;
            } elseif ($char === '<' && ! $quoted) {
                $angled = true;
            } elseif ($char === '>' && ! $quoted) {
                $angled = false;
            } elseif ($char === ',' && ! $quoted && ! $angled) {
                $parts[] = $current;
                $current = '';

                continue;
            }

            $current .= $char;
        }

        $parts[] = $current;

        $addresses = [];

        foreach ($parts as $part) {
            $part = trim($part);

            if ($part === '') {
                continue;
            }

            if (preg_match('/^(.*)<([^>]+)>\s*$/u', $part, $m) === 1) {
                $name = trim(trim($m[1]), '"\' ');
                $addresses[] = ['name' => $name === '' ? null : $name, 'email' => mb_strtolower(trim($m[2]))];
            } elseif (str_contains($part, '@')) {
                $addresses[] = ['name' => null, 'email' => mb_strtolower(trim($part, '"\' '))];
            }
        }

        return $addresses;
    }

    /**
     * Every top-level header exactly as Gmail returned it: original order and
     * casing, repeated headers kept.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{name: string, value: string}>
     */
    private function allHeaders(array $payload): array
    {
        /** @var list<array{name: string, value: string}> $list */
        $list = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];

        return array_map(
            fn (array $header): array => ['name' => (string) $header['name'], 'value' => (string) $header['value']],
            $list,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, string> lower-cased header name => first value
     */
    private function headers(array $payload): array
    {
        $headers = [];

        /** @var list<array{name: string, value: string}> $list */
        $list = is_array($payload['headers'] ?? null) ? $payload['headers'] : [];

        foreach ($list as $header) {
            $name = strtolower($header['name']);
            $headers[$name] ??= trim($header['value']);
        }

        return $headers;
    }

    /**
     * @param  array<string, mixed>  $part
     * @param  list<Attachment>  $attachments
     * @param  list<Forwarded>  $forwarded
     */
    private function walk(array $part, ?string &$text, ?string &$html, array &$attachments, array &$forwarded): void
    {
        $mime = strtolower((string) ($part['mimeType'] ?? ''));
        $filename = (string) ($part['filename'] ?? '');
        $filename = $filename === '' ? '' : FileName::clean($filename);
        /** @var array{data?: string, size?: int, attachmentId?: string} $body */
        $body = is_array($part['body'] ?? null) ? $part['body'] : [];

        $partHeaders = $this->headers($part);
        $contentId = isset($partHeaders['content-id']) ? trim($partHeaders['content-id'], '<> ') : null;
        $inline = str_starts_with(strtolower($partHeaders['content-disposition'] ?? ''), 'inline') || ($contentId !== null && $filename === '');

        // An image in the body without a name of its own is an attachment too.
        if ($filename === '' && str_starts_with($mime, 'image/') && isset($body['attachmentId'])) {
            $filename = 'inline-'.($part['partId'] ?? count($attachments)).'.'.(explode('/', $mime)[1] ?? 'img');
        }

        if ($filename !== '') {
            $attachments[] = [
                'filename' => $filename,
                'mime_type' => $mime,
                'size' => (int) ($body['size'] ?? 0),
                'attachment_id' => $body['attachmentId'] ?? null,
                'part_id' => isset($part['partId']) ? (string) $part['partId'] : null,
                'content_id' => $contentId,
                'is_inline' => $inline,
            ];
        } elseif (isset($body['data']) && ($mime === 'text/plain' || $mime === 'text/html')) {
            $decoded = $this->decode($body['data'], $this->charset($part));

            // The first part of each kind wins: later ones are usually forwarded
            // or quoted copies inside nested multiparts.
            if ($mime === 'text/plain') {
                $text ??= $decoded;
            } else {
                $html ??= $decoded;
            }
        }

        /** @var list<array<string, mixed>> $children */
        $children = is_array($part['parts'] ?? null) ? $part['parts'] : [];

        // A mail inside the mail: its own text, its own headers.
        if ($mime === 'message/rfc822') {
            $forwarded[] = $this->forwarded($part, $children, $attachments, $forwarded);

            return;
        }

        foreach ($children as $child) {
            $this->walk($child, $text, $html, $attachments, $forwarded);
        }
    }

    /**
     * Gmail puts the forwarded message's headers on the part itself or on its
     * first child, depending on how it was attached; either is read.
     *
     * @param  array<string, mixed>  $part
     * @param  list<array<string, mixed>>  $children
     * @param  list<Attachment>  $attachments
     * @param  list<Forwarded>  $forwarded
     * @return Forwarded
     */
    private function forwarded(array $part, array $children, array &$attachments, array &$forwarded): array
    {
        $headers = $this->headers($part);

        if (! isset($headers['message-id']) && ! isset($headers['from']) && isset($children[0])) {
            $headers = $this->headers($children[0]);
        }

        $text = null;
        $html = null;

        foreach ($children as $child) {
            $this->walk($child, $text, $html, $attachments, $forwarded);
        }

        $from = $this->addresses($headers['from'] ?? '')[0] ?? null;

        return [
            'message_id' => $headers['message-id'] ?? null,
            'from_name' => $from['name'] ?? null,
            'from_email' => $from['email'] ?? null,
            'subject' => $headers['subject'] ?? null,
            'date' => $this->date($headers['date'] ?? null)?->toIso8601String(),
            'body_text' => $text,
            'body_html' => $html,
        ];
    }

    /**
     * @param  array<string, mixed>  $part
     */
    private function charset(array $part): ?string
    {
        $contentType = $this->headers($part)['content-type'] ?? '';

        return preg_match('/charset="?([\w\-]+)"?/i', $contentType, $m) === 1 ? $m[1] : null;
    }

    private function decode(string $data, ?string $charset): string
    {
        $raw = (string) base64_decode(strtr($data, '-_', '+/'), true);

        if (mb_check_encoding($raw, 'UTF-8')) {
            return $raw;
        }

        try {
            $converted = mb_convert_encoding($raw, 'UTF-8', $charset ?? 'ISO-8859-1');
        } catch (Throwable) {
            // An unknown charset name: Latin-1 maps every byte, so it never fails.
            $converted = mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
        }

        return $converted === false ? mb_scrub($raw, 'UTF-8') : $converted;
    }

    private function date(?string $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        try {
            // Drop trailing comments like "(CEST)", which the parser rejects.
            return Carbon::parse(preg_replace('/\s*\([^)]*\)\s*$/', '', $value))->utc();
        } catch (Throwable) {
            return null;
        }
    }
}
