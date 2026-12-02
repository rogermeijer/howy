import { Link } from '@inertiajs/react';
import { Paperclip } from 'lucide-react';
import type { ComponentProps } from 'react';
import { useFormatDate } from '@/hooks/use-format-date';
import { useInitials } from '@/hooks/use-initials';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';

/**
 * Who wrote a message, as initials in a round badge; Howy's own in lime.
 */
export function MailAvatar({
    name,
    small = false,
    howy = false,
    className,
}: {
    name: string;
    small?: boolean;
    howy?: boolean;
    className?: string;
}) {
    const initials = useInitials();

    return (
        <span
            className={cn(
                'flex shrink-0 items-center justify-center rounded-full font-semibold text-cc-ink',
                howy ? 'bg-cc-accent' : 'bg-cc-raised',
                small ? 'size-8 text-[12px]' : 'size-10 text-[13px]',
                className,
            )}
        >
            {initials(name)}
        </span>
    );
}

/**
 * A message folded to one line: who, the start of what they wrote, and when.
 * Opens in place, or links to where it is read.
 */
export function MessageRow({
    sender,
    excerpt,
    date,
    attachment = false,
    onOpen,
    href,
}: {
    sender: string;
    excerpt: string;
    date: string | null;
    attachment?: boolean;
    onOpen?: () => void;
    href?: ComponentProps<typeof Link>['href'];
}) {
    const t = useTranslations();
    const formatDate = useFormatDate();

    const content = (
        <>
            <span className="flex justify-center">
                <MailAvatar name={sender} small />
            </span>
            <span className="truncate text-[14px] font-semibold">{sender}</span>
            <span className="hidden truncate text-[14px] text-cc-muted sm:block">
                {excerpt}
            </span>
            <span className="cc-caption flex items-center gap-2 whitespace-nowrap">
                {attachment && (
                    <Paperclip
                        className="size-3.5"
                        aria-label={t('Attachment')}
                    />
                )}
                {date &&
                    formatDate(date, {
                        dateStyle: undefined,
                        day: 'numeric',
                        month: 'short',
                    })}
            </span>
        </>
    );
    const className =
        'grid w-full cursor-pointer grid-cols-[40px_minmax(0,1fr)_auto] items-center gap-3.5 px-7 py-3.5 text-left transition-colors hover:bg-cc-bg sm:grid-cols-[40px_160px_minmax(0,1fr)_auto]';

    return href !== undefined ? (
        <Link href={href} className={className}>
            {content}
        </Link>
    ) : (
        <button
            type="button"
            onClick={onOpen}
            aria-expanded={false}
            className={className}
        >
            {content}
        </button>
    );
}
