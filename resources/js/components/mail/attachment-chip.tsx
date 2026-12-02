import { Form, Link } from '@inertiajs/react';
import {
    AlertTriangle,
    BookOpen,
    Download,
    Eye,
    FileText,
    Plus,
} from 'lucide-react';
import { cloneElement } from 'react';
import type { ReactElement } from 'react';
import EmailAttachmentController from '@/actions/App/Http/Controllers/EmailAttachmentController';
import { useKeptOut } from '@/components/mail/kept-out';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import attachmentRoutes from '@/routes/emails/attachments';
import documentRoutes from '@/routes/knowledge/documents';
import type { MailAttachment } from '@/types';

type Props = {
    emailId: number;
    attachment: MailAttachment;
    /** May add an attachment that was left out to the knowledge base. */
    canAdd: boolean;
};

/** English source strings, translated where they are rendered. */
const decisionLabels: Record<string, string> = {
    known: 'Already in the knowledge base',
    ignored: 'Not added',
    unsupported: 'Cannot be read',
    too_large: 'Too large',
    decorative: 'Image too small to read',
    forwarded: 'Read as forwarded mail',
    failed: 'Could not be fetched',
};

/**
 * An attachment and what became of it: the document it is now (new, waiting
 * for approval, already known, or kept out), or why it was left out. On its right
 * what can be done with it: look at it, download it, add it.
 */
export function AttachmentChip({ emailId, attachment, canAdd }: Props) {
    const t = useTranslations();
    const keptOut = useKeptOut();
    const document = attachment.document;

    const status = document
        ? document.status === 'review'
            ? t('Ready for approval')
            : document.keptOut
              ? keptOut(document.keptOut)
              : document.status === 'ready'
                ? attachment.decision === 'known'
                    ? t(decisionLabels.known)
                    : t('In the knowledge base')
                : document.status === 'failed'
                  ? t('Processing failed')
                  : t('Being processed')
        : attachment.decision
          ? t(decisionLabels[attachment.decision] ?? 'Not added')
          : null;

    const misfit = document?.misfit ?? null;
    const reason = misfit?.reason ?? attachment.reason;

    const size =
        attachment.size >= 1024 * 1024
            ? `${(attachment.size / 1024 / 1024).toFixed(1)} MB`
            : `${Math.max(1, Math.round(attachment.size / 1024))} KB`;

    const label = (
        <span className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5 py-2 pl-3.5">
            <FileText className="size-4 shrink-0 text-cc-subtle" />
            <span className="font-semibold break-all">
                {attachment.filename}
            </span>
            <span className="text-cc-subtle">{size}</span>
            {status && (
                <span className="text-[12px] font-medium text-cc-muted">
                    · {status}
                </span>
            )}
            {misfit && (
                <span className="inline-flex items-center gap-1 text-[12px] font-semibold text-cc-pending-fg">
                    <AlertTriangle className="size-3.5 shrink-0" />
                    {misfit.label}
                </span>
            )}
        </span>
    );

    const fileUrl = attachmentRoutes.show.url([emailId, attachment.index]);
    const addable = canAdd && attachment.canAdd;
    const actions =
        attachment.canFetch || addable || document !== null ? (
            <span className="flex shrink-0 items-center gap-0.5 border-l border-cc-border px-1">
                {attachment.canFetch && attachment.canView && (
                    <Action label={t('View')} name={attachment.filename}>
                        <a
                            href={fileUrl}
                            target="_blank"
                            rel="noopener"
                            className={actionClass}
                        >
                            <Eye className="size-4" />
                        </a>
                    </Action>
                )}
                {attachment.canFetch && (
                    <Action label={t('Download')} name={attachment.filename}>
                        <a
                            href={attachmentRoutes.show.url(
                                [emailId, attachment.index],
                                { query: { download: 1 } },
                            )}
                            download
                            className={actionClass}
                        >
                            <Download className="size-4" />
                        </a>
                    </Action>
                )}
                {document && (
                    <Action
                        label={t('Open in the knowledge base')}
                        name={attachment.filename}
                    >
                        <Link
                            href={documentRoutes.show(document.id)}
                            className={actionClass}
                        >
                            <BookOpen className="size-4" />
                        </Link>
                    </Action>
                )}
                {addable && (
                    <Form
                        {...EmailAttachmentController.store.form([
                            emailId,
                            attachment.index,
                        ])}
                        options={{ preserveScroll: true }}
                        className="flex"
                    >
                        {({ processing }) => (
                            <Action
                                label={
                                    document
                                        ? t('Process it anyway')
                                        : t('Add to knowledge base')
                                }
                                name={attachment.filename}
                            >
                                <button
                                    type="submit"
                                    disabled={processing}
                                    className={cn(
                                        actionClass,
                                        'disabled:opacity-50',
                                    )}
                                >
                                    <Plus
                                        className="size-4"
                                        strokeWidth={2.5}
                                    />
                                </button>
                            </Action>
                        )}
                    </Form>
                )}
            </span>
        ) : null;

    return (
        <li
            className={cn(
                'flex max-w-full items-stretch rounded-[10px] border-[1.5px] bg-cc-panel text-[13px]',
                actions === null && 'pr-3.5',
                document?.status === 'review'
                    ? 'border-cc-pending-fg/40 bg-cc-pending-bg/50'
                    : 'border-cc-border',
            )}
        >
            {reason ? (
                <Tooltip>
                    <TooltipTrigger asChild>{label}</TooltipTrigger>
                    <TooltipContent className="max-w-[320px]">
                        {reason}
                    </TooltipContent>
                </Tooltip>
            ) : (
                label
            )}
            {actions !== null && (
                <span className="ml-3 flex items-stretch">{actions}</span>
            )}
        </li>
    );
}

const actionClass =
    'flex size-10 cursor-pointer items-center justify-center rounded-lg text-cc-muted transition-colors hover:bg-cc-raised hover:text-cc-ink';

/** One icon of an attachment, named for who cannot see what it means. */
function Action({
    label,
    name,
    children,
}: {
    label: string;
    name: string;
    children: ReactElement<{ 'aria-label'?: string }>;
}) {
    return (
        <Tooltip>
            <TooltipTrigger asChild>
                {cloneElement(children, { 'aria-label': `${label}: ${name}` })}
            </TooltipTrigger>
            <TooltipContent>{label}</TooltipContent>
        </Tooltip>
    );
}
