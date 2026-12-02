import { Head, Link, router } from '@inertiajs/react';
import { Bug, Search as SearchIcon } from 'lucide-react';
import { useState } from 'react';
import { PageHeader } from '@/components/cc/page-header';
import { AboutTags } from '@/components/knowledge/entities/about-tags';
import { EntityPicker } from '@/components/knowledge/entities/entity-picker';
import { RichText } from '@/components/knowledge/rich-text';
import {
    EmailSourceChip,
    SourceChip,
} from '@/components/knowledge/source-chip';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';
import { knowledge } from '@/routes';
import knowledgeRoutes from '@/routes/knowledge';
import type { FactStatus, Option } from '@/types';

type PassageView = {
    documentId: number;
    versionId: number;
    versionNumber: number;
    documentTitle: string;
    sectionId: number | null;
    headingPath: string;
    pageFrom: number | null;
    pageTo: number | null;
    text: string;
    score: number;
    tokenCount: number;
    ranks: { vector: number | null; text: number | null };
    wholeSection: boolean;
    about: { id: number; name: string }[];
};

type FactHitView = {
    id: number;
    statement: string;
    status: FactStatus;
    validFrom: string | null;
    documentId: number | null;
    documentTitle: string | null;
    sectionId: number | null;
    headingPath: string | null;
    pageFrom: number | null;
    emailId: number | null;
    emailSubject: string | null;
    sourcesCount: number;
    sourceRemoved: boolean;
    about: { id: number; name: string }[];
};

type Props = {
    query: {
        q: string;
        type: string | null;
        /** Only what holds for the whole organisation. */
        company: boolean;
        about: { id: number; name: string; type: string } | null;
    };
    /** There are clients, projects and so on to look at one of. */
    canScope: boolean;
    types: Option[];
    result: {
        tokenCount: number;
        usedVectors: boolean;
        passages: PassageView[];
        facts: FactHitView[];
    } | null;
    canDebug: boolean;
};

const ALL = '__all__';
const COMPANY = 'company';
const PICK = '__pick__';

export default function KnowledgeSearchPage({
    query,
    canScope,
    types,
    result,
    canDebug,
}: Props) {
    const t = useTranslations();
    const [q, setQ] = useState(query.q);
    const [type, setType] = useState(query.type ?? ALL);
    const [debug, setDebug] = useState(false);
    const [picking, setPicking] = useState(false);
    const about = query.about
        ? String(query.about.id)
        : query.company
          ? COMPANY
          : ALL;

    const search = (scope: string) =>
        router.get(
            knowledgeRoutes.search().url,
            {
                q,
                type: type === ALL ? undefined : type,
                about: scope === ALL ? undefined : scope,
            },
            { preserveState: true },
        );

    const submit = (event?: React.FormEvent) => {
        event?.preventDefault();
        search(about);
    };

    return (
        <>
            <Head
                title={query.q ? `${query.q} · ${t('Search')}` : t('Search')}
            />

            <div className="flex flex-col gap-7">
                <PageHeader
                    title={t('Search the knowledge base')}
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
                                {t('Search')}
                            </span>
                        </div>
                    }
                    description={t(
                        'Ask a question in your own words. You get the passages an answer would be built from, each with its exact source.',
                    )}
                />

                <form
                    onSubmit={submit}
                    className="flex flex-col gap-3 sm:flex-row"
                >
                    <label className="flex h-12 shrink-0 items-center gap-3 rounded-xl border-[1.5px] border-cc-border-strong bg-cc-panel px-4 focus-within:border-cc-ink sm:flex-1">
                        <SearchIcon className="size-5 shrink-0 text-cc-subtle" />
                        <input
                            type="search"
                            value={q}
                            onChange={(event) => setQ(event.target.value)}
                            placeholder={t(
                                'e.g. How many days of leave do I get after ten years?',
                            )}
                            aria-label={t('Question')}
                            autoFocus
                            className="min-w-0 flex-1 border-none bg-transparent text-[15px] text-cc-ink outline-none placeholder:text-cc-subtle"
                        />
                    </label>
                    <Select value={type} onValueChange={setType}>
                        <SelectTrigger
                            className="h-12 w-full sm:w-[190px]"
                            aria-label={t('Type')}
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={ALL}>
                                {t('All types')}
                            </SelectItem>
                            {types.map((option) => (
                                <SelectItem
                                    key={option.value}
                                    value={option.value}
                                >
                                    {option.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <Button type="submit" className="h-12 px-6">
                        {t('Search')}
                    </Button>
                </form>

                {canScope && (
                    <div className="flex flex-wrap items-center gap-3">
                        <Select
                            value={about}
                            onValueChange={(value) =>
                                value === PICK
                                    ? setPicking(true)
                                    : search(value)
                            }
                        >
                            <SelectTrigger
                                className="h-11 w-full bg-cc-panel sm:w-[280px]"
                                aria-label={t('About')}
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value={ALL}>
                                    {t('About anything')}
                                </SelectItem>
                                <SelectItem value={COMPANY}>
                                    {t('Only the whole organisation')}
                                </SelectItem>
                                {query.about && (
                                    <SelectItem value={String(query.about.id)}>
                                        {query.about.name}
                                    </SelectItem>
                                )}
                                <SelectItem value={PICK}>
                                    {t('Choose one…')}
                                </SelectItem>
                            </SelectContent>
                        </Select>
                        <span className="cc-caption">
                            {query.about
                                ? t(
                                      'What is about :name first, then what holds for the whole organisation.',
                                      { name: query.about.name },
                                  )
                                : query.company
                                  ? t(
                                        'Only what holds for the whole organisation.',
                                    )
                                  : t('Everything, with what it is about.')}
                        </span>
                        <EntityPicker
                            open={picking}
                            onOpenChange={setPicking}
                            title={t('Search in what is known about')}
                            onPick={(entity) => {
                                setPicking(false);
                                search(String(entity.id));
                            }}
                        />
                    </div>
                )}

                {result && (
                    <div className="flex flex-col gap-5">
                        <div className="flex flex-wrap items-center justify-between gap-3">
                            <p className="cc-caption">
                                {result.passages.length === 0 &&
                                result.facts.length === 0
                                    ? t(
                                          'Nothing in the knowledge base matches this question.',
                                      )
                                    : t(
                                          ':passages passages and :facts facts · ~:tokens tokens',
                                          {
                                              passages: result.passages.length,
                                              facts: result.facts.length,
                                              tokens: result.tokenCount,
                                          },
                                      )}
                                {!result.usedVectors &&
                                    ` · ${t('text search only')}`}
                            </p>
                            {canDebug && (
                                <button
                                    type="button"
                                    onClick={() => setDebug(!debug)}
                                    className={cn(
                                        'cc-pill inline-flex items-center gap-1.5',
                                        debug && 'cc-pill-active',
                                    )}
                                >
                                    <Bug className="size-3.5" />
                                    {t('Ranking details')}
                                </button>
                            )}
                        </div>

                        {result.facts.length > 0 && (
                            <section className="cc-panel flex flex-col gap-3 p-5">
                                <h2 className="cc-label">{t('Facts')}</h2>
                                <ul className="flex flex-col gap-2.5">
                                    {result.facts.map((fact) => (
                                        <li
                                            key={fact.id}
                                            className="flex flex-col gap-1.5 rounded-lg bg-cc-bg px-3.5 py-3"
                                        >
                                            <span className="cc-body">
                                                {fact.statement}
                                            </span>
                                            <span className="flex flex-wrap items-center gap-2">
                                                <AboutTags
                                                    about={fact.about}
                                                    showCompany={canScope}
                                                />
                                                {fact.emailId !== null ? (
                                                    <EmailSourceChip
                                                        subject={
                                                            fact.emailSubject ||
                                                            t('(no subject)')
                                                        }
                                                        emailId={fact.emailId}
                                                    />
                                                ) : fact.sourceRemoved ? (
                                                    <span className="cc-caption">
                                                        {t(':title (removed)', {
                                                            title:
                                                                fact.documentTitle ??
                                                                '',
                                                        })}
                                                    </span>
                                                ) : (
                                                    <SourceChip
                                                        documentId={
                                                            fact.documentId
                                                        }
                                                        title={
                                                            fact.documentTitle
                                                        }
                                                        headingPath={
                                                            fact.headingPath
                                                        }
                                                        pageFrom={fact.pageFrom}
                                                        sectionId={
                                                            fact.sectionId
                                                        }
                                                    />
                                                )}
                                                {fact.sourcesCount > 1 && (
                                                    <span className="cc-caption">
                                                        {t(
                                                            '+:count more sources',
                                                            {
                                                                count:
                                                                    fact.sourcesCount -
                                                                    1,
                                                            },
                                                        )}
                                                    </span>
                                                )}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            </section>
                        )}

                        {result.passages.map((passage, index) => (
                            <article
                                key={`${passage.sectionId}-${index}`}
                                className="cc-panel flex flex-col gap-3 p-5"
                            >
                                <header className="flex flex-wrap items-center justify-between gap-2">
                                    <SourceChip
                                        documentId={passage.documentId}
                                        title={passage.documentTitle}
                                        versionNumber={passage.versionNumber}
                                        headingPath={passage.headingPath}
                                        pageFrom={passage.pageFrom}
                                        sectionId={passage.sectionId}
                                    />
                                    <AboutTags
                                        about={passage.about}
                                        showCompany={canScope}
                                    />
                                    {debug && (
                                        <span className="font-mono text-[11px] text-cc-subtle">
                                            rrf {passage.score} · vec #
                                            {passage.ranks.vector ?? '–'} · fts
                                            #{passage.ranks.text ?? '–'} ·{' '}
                                            {passage.tokenCount} tok
                                            {passage.wholeSection
                                                ? ' · section'
                                                : ' · window'}
                                        </span>
                                    )}
                                </header>
                                <p className="cc-caption">
                                    {passage.headingPath}
                                </p>
                                <RichText text={passage.text} />
                            </article>
                        ))}
                    </div>
                )}
            </div>
        </>
    );
}
