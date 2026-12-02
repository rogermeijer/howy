import { Paperclip, Quote, Reply } from 'lucide-react';
import { useState } from 'react';
import { BRAND_NAME } from '@/components/brand/brand';
import { WithHowy } from '@/components/brand/howy-name';
import { AttachmentChip } from '@/components/mail/attachment-chip';
import { MailFrame } from '@/components/mail/mail-frame';
import { MailAvatar } from '@/components/mail/message-parts';
import type { TimelinePlace } from '@/components/mail/timeline';
import { TimelineItem } from '@/components/mail/timeline';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import type { ThreadAddress, ThreadMessage as Message } from '@/types';

export const messageAnchor = (id: number) => `message-${id}`;

/**
 * An email of a thread, in full or folded to one line. Howy's own, sent from
 * the mailbox, carries Howy's name and colour.
 */
export function ThreadMessage({
    message,
    place,
    open,
    onToggle,
    onJump,
    canReview,
}: {
    message: Message;
    place: TimelinePlace;
    open: boolean;
    onToggle: () => void;
    onJump: (id: number) => void;
    /** May add an attachment that was left out to the knowledge base. */
    canReview: boolean;
}) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const [quotesOpen, setQuotesOpen] = useState(false);
    const [tailOpen, setTailOpen] = useState(false);

    const sender = message.isHowy
        ? BRAND_NAME
        : (message.fromName ?? message.fromEmail ?? '');
    const count = message.quotes.length;
    const list = (addresses: ThreadAddress[]) =>
        addresses.map((address) => address.email).join(', ');
    const recipients = [
        ...(message.to.length > 0
            ? [t('to :recipients', { recipients: list(message.to) })]
            : []),
        ...(message.cc.length > 0
            ? [t('cc :recipients', { recipients: list(message.cc) })]
            : []),
    ].join(' · ');

    const avatar = (
        <span
            className={cn(
                'h-fit rounded-full ring-4 ring-cc-bg',
                open ? 'mt-3.5' : 'mt-3',
            )}
        >
            <MailAvatar
                name={sender}
                howy={message.isHowy}
                small
                className={
                    message.isHowy
                        ? undefined
                        : 'bg-cc-panel ring-[1.5px] ring-cc-border-strong ring-inset'
                }
            />
        </span>
    );

    if (!open) {
        return (
            <TimelineItem
                id={messageAnchor(message.id)}
                place={place}
                center={28}
                node={avatar}
            >
                <button
                    type="button"
                    onClick={onToggle}
                    aria-expanded={false}
                    className={cn(
                        'flex min-h-14 min-w-0 cursor-pointer flex-wrap items-center gap-x-4 gap-y-1 rounded-[20px] border bg-cc-panel px-5 py-3 text-left text-[14px] transition-colors hover:border-cc-border-strong sm:px-6',
                        message.isHowy
                            ? 'border-cc-accent-hover bg-cc-wash'
                            : 'border-cc-border',
                    )}
                >
                    <span className="font-semibold">{sender}</span>
                    <span className="min-w-[120px] flex-1 truncate text-cc-muted">
                        {message.excerpt}
                    </span>
                    <span className="cc-caption flex items-center gap-2 whitespace-nowrap">
                        {message.attachments.length > 0 && (
                            <Paperclip
                                className="size-3.5"
                                aria-label={t('Attachment')}
                            />
                        )}
                        {message.receivedAt &&
                            formatDate(message.receivedAt, {
                                dateStyle: undefined,
                                day: 'numeric',
                                month: 'short',
                            })}
                    </span>
                </button>
            </TimelineItem>
        );
    }

    return (
        <TimelineItem
            id={messageAnchor(message.id)}
            place={place}
            center={30}
            node={avatar}
        >
            <article
                className={cn(
                    'min-w-0 overflow-hidden rounded-[20px] border bg-cc-panel',
                    message.isHowy
                        ? 'border-cc-accent-hover'
                        : 'border-cc-border',
                )}
            >
                <button
                    type="button"
                    onClick={onToggle}
                    aria-expanded
                    className={cn(
                        'relative flex w-full cursor-pointer flex-wrap items-start justify-between gap-x-4 gap-y-1 border-b border-cc-border px-5 py-3.5 text-left shadow-[0_4px_10px_-6px_rgb(13_27_30/0.18)] sm:px-6',
                        message.isHowy ? 'bg-cc-wash' : 'bg-cc-bg/60',
                    )}
                >
                    <span className="flex min-w-0 flex-col gap-0.5">
                        <span className="text-[15px] break-words">
                            <span className="font-semibold">
                                {message.isHowy ? (
                                    <WithHowy text={sender} />
                                ) : (
                                    sender
                                )}
                            </span>{' '}
                            {(message.isHowy || message.fromName) && (
                                <span className="text-cc-subtle">
                                    {message.fromEmail}
                                </span>
                            )}
                        </span>
                        {recipients && (
                            <span className="cc-caption break-words">
                                {recipients}
                            </span>
                        )}
                    </span>
                    {message.receivedAt && (
                        <span className="cc-caption shrink-0">
                            {formatDate(message.receivedAt, {
                                dateStyle: 'medium',
                                timeStyle: 'short',
                            })}
                        </span>
                    )}
                </button>

                <div className="flex flex-col gap-3.5 px-5 pt-5 pb-5 sm:px-6">
                    {message.repliesTo && (
                        <p className="flex items-center gap-2 text-[13px] text-cc-subtle">
                            <Reply className="size-3.5 shrink-0" />
                            <span>
                                <WithHowy
                                    text={t('A reply to Howy’s mail: :mail', {
                                        mail: message.repliesTo.label,
                                    })}
                                />
                            </span>
                        </p>
                    )}
                    {message.contentLayout ? (
                        <MailFrame
                            html={message.contentLayout}
                            title={t('Email from :sender', { sender })}
                        />
                    ) : message.contentHtml ? (
                        <div
                            className="cc-email-body"
                            // Sanitised on the server: no scripts, styles, handlers or images.
                            dangerouslySetInnerHTML={{
                                __html: message.contentHtml,
                            }}
                        />
                    ) : (
                        <div className="cc-email-body whitespace-pre-line">
                            {message.contentText ? (
                                <Linked text={message.contentText} />
                            ) : (
                                t('This email has no plain-text body.')
                            )}
                        </div>
                    )}
                    {message.contentTail && tailOpen && (
                        <div className="text-[13px] leading-[1.6] whitespace-pre-line text-cc-muted">
                            {message.contentTail}
                        </div>
                    )}
                    {message.contentTail && (
                        <MoreDots
                            open={tailOpen}
                            label={
                                tailOpen
                                    ? t('Hide the rest of this email')
                                    : t('Show the rest of this email')
                            }
                            onClick={() => setTailOpen(!tailOpen)}
                        />
                    )}

                    {message.attachments.length > 0 && (
                        <ul className="flex flex-wrap gap-2 pt-1">
                            {message.attachments.map((attachment) => (
                                <AttachmentChip
                                    key={attachment.index}
                                    emailId={message.id}
                                    attachment={attachment}
                                    canAdd={canReview}
                                />
                            ))}
                        </ul>
                    )}

                    {count > 0 &&
                        (quotesOpen ? (
                            <div className="flex flex-col gap-2.5 pt-1">
                                <div className="flex items-center justify-between gap-3">
                                    <span className="cc-label">
                                        {count === 1
                                            ? t('Quoted · 1 earlier message')
                                            : t(
                                                  'Quoted · :count earlier messages',
                                                  { count },
                                              )}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() =>
                                            setQuotesOpen(!quotesOpen)
                                        }
                                        aria-expanded
                                        className="cursor-pointer py-1 text-[13px] font-semibold underline underline-offset-[3px]"
                                    >
                                        {t('Hide')}
                                    </button>
                                </div>
                                {message.quotes.map((quote, index) => (
                                    <blockquote
                                        key={index}
                                        className="flex flex-col gap-2 rounded-xl bg-cc-bg px-4 py-3.5"
                                    >
                                        <div className="flex items-center gap-2.5">
                                            <Quote className="size-3.5 shrink-0 fill-cc-border-strong text-cc-border-strong" />
                                            <span className="min-w-0 flex-1 truncate text-[13px]">
                                                <span className="font-semibold">
                                                    {quote.name ??
                                                        t('Earlier message')}
                                                </span>
                                                {(quote.date ||
                                                    quote.dateText) && (
                                                    <span className="text-cc-subtle">
                                                        {' · '}
                                                        {quote.date
                                                            ? formatDate(
                                                                  quote.date,
                                                                  {
                                                                      dateStyle:
                                                                          'medium',
                                                                      timeStyle:
                                                                          'short',
                                                                  },
                                                              )
                                                            : quote.dateText}
                                                    </span>
                                                )}
                                            </span>
                                            {quote.messageId !== null && (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onJump(quote.messageId!)
                                                    }
                                                    className="shrink-0 cursor-pointer text-[12px] font-semibold text-cc-muted hover:text-cc-ink"
                                                >
                                                    {t('In this conversation')}{' '}
                                                    ↓
                                                </button>
                                            )}
                                        </div>
                                        <p className="text-[14px] leading-[1.6] whitespace-pre-line text-cc-muted">
                                            {quote.text}
                                        </p>
                                    </blockquote>
                                ))}
                            </div>
                        ) : (
                            <MoreDots
                                open={false}
                                label={
                                    count === 1
                                        ? t(
                                              'Show quoted text (1 earlier message)',
                                          )
                                        : t(
                                              'Show quoted text (:count earlier messages)',
                                              { count },
                                          )
                                }
                                onClick={() => setQuotesOpen(true)}
                            />
                        ))}
                </div>
            </article>
        </TimelineItem>
    );
}

function MoreDots({
    open,
    label,
    onClick,
}: {
    open: boolean;
    label: string;
    onClick: () => void;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-expanded={open}
            aria-label={label}
            title={label}
            className="flex h-6 w-11 cursor-pointer items-center justify-center gap-[3px] self-start rounded-full border-[1.5px] border-cc-border bg-cc-bg text-cc-muted transition-colors hover:border-cc-border-strong hover:text-cc-ink"
        >
            <span className="size-1 rounded-full bg-current" />
            <span className="size-1 rounded-full bg-current" />
            <span className="size-1 rounded-full bg-current" />
        </button>
    );
}

/** Text with the addresses in it as links, as mail clients make them. */
function Linked({ text }: { text: string }) {
    return text
        .split(/(https?:\/\/[^\s<>"]*[^\s<>".,;:!?)\]'])/i)
        .map((part, index) =>
            index % 2 === 0 ? (
                part
            ) : (
                <a
                    key={index}
                    href={part}
                    target="_blank"
                    rel="noopener noreferrer nofollow"
                >
                    {part}
                </a>
            ),
        );
}
