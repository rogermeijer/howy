import { Head, Link } from '@inertiajs/react';
import { ArrowRightLeft, FileText, Mail } from 'lucide-react';
import { WithHowy } from '@/components/brand/howy-name';
import { PageHeader } from '@/components/cc/page-header';
import { useAccountUpdates } from '@/hooks/use-account-updates';
import { useFormatDate } from '@/hooks/use-format-date';
import { useTranslations } from '@/hooks/use-translations';
import { knowledge } from '@/routes';
import contributionRoutes from '@/routes/knowledge/contributions';
import type { ContributionRow } from '@/types';

type Props = {
    contributions: ContributionRow[];
};

/**
 * What waits before it reaches the knowledge base, one row per mail or upload.
 * Each is checked and approved on a page of its own.
 */
export default function Approvals({ contributions }: Props) {
    const t = useTranslations();

    // What comes to wait, or is dealt with elsewhere, shows as it happens.
    useAccountUpdates('approvals', ['contributions']);
    useAccountUpdates('runs', ['contributions']);

    return (
        <>
            <Head title={t('Ready for approval')} />

            <div className="flex flex-col gap-7">
                <PageHeader
                    title={t('Ready for approval')}
                    breadcrumb={
                        <div className="cc-caption flex items-center gap-2">
                            <Link
                                href={knowledge()}
                                className="text-cc-subtle transition-colors hover:text-cc-ink"
                            >
                                {t('Knowledge base')}
                            </Link>
                            <span>/</span>
                            <span className="font-medium text-cc-ink">
                                {t('Ready for approval')}
                            </span>
                        </div>
                    }
                    description={
                        <WithHowy
                            text={t(
                                'What Howy processed from uploads and mail. None of it is searched until you approve it.',
                            )}
                        />
                    }
                />

                {contributions.length === 0 ? (
                    <div className="cc-panel cc-caption px-6 py-10 text-center">
                        {t('Nothing waits for your approval.')}
                    </div>
                ) : (
                    <ul className="flex flex-col gap-2.5">
                        {contributions.map((row) => (
                            <li key={row.runId}>
                                <Row row={row} />
                            </li>
                        ))}
                    </ul>
                )}
            </div>
        </>
    );
}

function Row({ row }: { row: ContributionRow }) {
    const t = useTranslations();
    const formatDate = useFormatDate();
    const Icon = row.correction
        ? ArrowRightLeft
        : row.from === null
          ? FileText
          : Mail;
    const misfit = row.documents.find((document) => document.misfit)?.misfit;

    const brought = [
        row.statements === 1
            ? t('1 fact from the email')
            : row.statements > 1
              ? t(':count facts from the email', { count: row.statements })
              : null,
        row.questions === 1
            ? t('1 name to place')
            : row.questions > 1
              ? t(':count names to place', { count: row.questions })
              : null,
        ...row.documents.map((document) =>
            document.replaces === null
                ? document.title
                : t(':title, replaces version :version', {
                      title: document.title ?? '',
                      version: document.replaces,
                  }),
        ),
    ].filter(Boolean);

    const tags = [
        row.open === 1
            ? { label: t('1 to choose'), style: 'cc-tag-action' }
            : row.open > 1
              ? {
                    label: t(':count to choose', { count: row.open }),
                    style: 'cc-tag-action',
                }
              : null,
        row.open === 0 && row.conflicts > 0
            ? {
                  label:
                      row.conflicts === 1
                          ? t('1 conflict')
                          : t(':count conflicts', { count: row.conflicts }),
                  style: 'cc-tag-noise',
              }
            : null,
        misfit ? { label: misfit, style: 'cc-tag-pending' } : null,
        row.requests > 0
            ? {
                  label: t('The sender asked something'),
                  style: 'cc-tag-question',
              }
            : null,
        row.processing > 0
            ? { label: t('Something still follows'), style: 'cc-tag-question' }
            : null,
    ].filter((tag) => tag !== null);

    return (
        <Link
            href={contributionRoutes.show(row.runId)}
            className="cc-panel flex flex-wrap items-center justify-between gap-x-6 gap-y-3 px-5 py-4 transition-colors hover:border-cc-border-strong sm:px-6"
        >
            <span className="flex min-w-0 flex-[1_1_360px] items-start gap-3">
                <span className="flex size-10 shrink-0 items-center justify-center rounded-xl bg-cc-raised">
                    <Icon className="size-[18px]" strokeWidth={1.8} />
                </span>
                <span className="flex min-w-0 flex-col gap-1">
                    <span className="text-[16px] leading-[1.4] font-bold break-words">
                        {row.title || t('(no subject)')}
                    </span>
                    <span className="cc-caption">
                        {[
                            row.correction
                                ? t('Corrected by :name', {
                                      name: row.by ?? t('unknown'),
                                  })
                                : row.find
                                  ? t('Found in what is known already')
                                  : (row.from ??
                                    t('Uploaded by :name', {
                                        name: row.uploadedBy ?? t('unknown'),
                                    })),
                            row.at &&
                                formatDate(row.at, {
                                    dateStyle: 'medium',
                                    timeStyle: 'short',
                                }),
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </span>
                    {brought.length > 0 && (
                        <span className="text-[14px] leading-[1.5] break-words">
                            {brought.join(' · ')}
                        </span>
                    )}
                </span>
            </span>
            <span className="flex flex-wrap items-center gap-2">
                {tags.map((tag) => (
                    <span key={tag.label} className={`cc-tag ${tag.style}`}>
                        {tag.label}
                    </span>
                ))}
                <span className="inline-flex min-h-11 items-center rounded-full border-[1.5px] border-cc-border-strong px-4 text-[14px] font-semibold">
                    {t('Check')}
                </span>
            </span>
        </Link>
    );
}
