import { Link } from '@inertiajs/react';
import { AlertTriangle, FileText, Mail } from 'lucide-react';
import type { ReactNode } from 'react';
import type { InterpretationKind } from '@/components/cc/tag';
import { Tag } from '@/components/cc/tag';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import emailRoutes from '@/routes/emails';
import documentRoutes from '@/routes/knowledge/documents';
import type { InterpretationSource, InterpretedStatement } from '@/types';

const verdictKinds: Record<
    InterpretedStatement['verdict'],
    InterpretationKind
> = {
    new: 'knowledge',
    duplicate: 'noise',
    conflict: 'action',
    exception: 'knowledge',
};

const verdictLabels: Record<InterpretedStatement['verdict'], string> = {
    new: 'Added',
    duplicate: 'Already known',
    conflict: 'Conflict',
    exception: 'Exception',
};

/**
 * One statement a mail makes, with its verdict: what the knowledge base says
 * when it contradicts it, why someone should look, where it came from. What
 * follows it (a decision, who decided) is the children.
 */
export function StatementCard({
    statement,
    children,
}: {
    statement: InterpretedStatement;
    children?: ReactNode;
}) {
    const t = useTranslations();

    return (
        <li className="flex flex-col gap-3 rounded-xl border border-cc-border bg-cc-panel p-4 text-cc-ink">
            <Tag
                kind={verdictKinds[statement.verdict]}
                label={t(verdictLabels[statement.verdict])}
                className="self-start"
            />
            <p className="text-[15px] leading-[1.5] font-medium text-cc-ink">
                {statement.statement}
            </p>
            {(statement.verdict === 'conflict' ||
                statement.verdict === 'exception') &&
                statement.existingStatement && (
                    <div className="flex flex-col gap-1.5 border-l-2 border-cc-accent pl-3">
                        <span className="text-[12px] text-cc-subtle">
                            {statement.verdict === 'exception'
                                ? t('The rule for the whole organisation')
                                : t('The knowledge base says')}
                        </span>
                        <p className="text-[13px] leading-[1.5] text-cc-muted">
                            {statement.existingStatement}
                        </p>
                        {statement.existingSource && (
                            <SourceLink
                                source={statement.existingSource}
                                className="self-start"
                            />
                        )}
                    </div>
                )}
            {statement.explanation && (
                <p className="text-[13px] leading-[1.5] text-cc-muted">
                    {statement.explanation}
                </p>
            )}
            {statement.corrects && (
                <p className="text-[12px] text-cc-muted">
                    {t('Takes the place of: “:statement”', {
                        statement: statement.corrects,
                    })}
                </p>
            )}
            {statement.review === 'replaced' && (
                <p className="text-[12px] text-cc-muted">
                    {t('Corrected by a later email')}
                </p>
            )}
            {statement.fromHistory && (
                <p className="text-[12px] text-cc-muted">
                    {t('From earlier in the thread')}
                </p>
            )}
            {statement.flag && (
                <p className="flex gap-2 rounded-[8px] bg-cc-pending-bg px-3 py-2 text-[13px] leading-[1.5] text-cc-pending-fg">
                    <AlertTriangle className="mt-0.5 size-3.5 shrink-0" />
                    <span>{statement.flag}</span>
                </p>
            )}
            {children}
        </li>
    );
}

/**
 * Where a fact a statement was held against comes from, as a link.
 */
export function SourceLink({
    source,
    className = '',
}: {
    source: InterpretationSource;
    className?: string;
}) {
    const t = useTranslations();
    const href =
        source.type === 'email'
            ? emailRoutes.show(source.id)
            : documentRoutes.show(source.id, {
                  query: source.sectionId
                      ? { section: source.sectionId }
                      : undefined,
              });
    const lastHeading = source.headingPath?.split(' › ').at(-1);
    const label =
        source.type === 'email'
            ? source.title || t('(no subject)')
            : [
                  source.title,
                  lastHeading ? `§ ${lastHeading}` : null,
                  source.page ? t('p. :page', { page: source.page }) : null,
              ]
                  .filter(Boolean)
                  .join(' · ');

    return (
        <Link
            href={href}
            className={cn(
                'inline-flex max-w-full items-center gap-1.5 rounded-md border px-2 py-1 text-[12px] font-medium transition-colors',
                'border-cc-border bg-cc-panel text-cc-muted hover:border-cc-border-strong hover:text-cc-ink',
                className,
            )}
        >
            {source.type === 'email' ? (
                <Mail className="size-3.5 shrink-0" />
            ) : (
                <FileText className="size-3.5 shrink-0" />
            )}
            <span className="truncate">{label}</span>
        </Link>
    );
}
