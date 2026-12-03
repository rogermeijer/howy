import { Link } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { MarkdownTable } from '@/components/knowledge/rich-text';
import { useTranslations } from '@/hooks/use-translations';
import documentRoutes from '@/routes/knowledge/documents';

/** A fact's place in the document, as the source endpoint returns it. */
type Passage = {
    sectionId: number | null;
    heading: string | null;
    versionNumber: number | null;
    before: string;
    quote: string | null;
    after: string;
    exact: boolean;
    statement: string;
};

/**
 * Where a fact stands in its document: its section's passage, the words that
 * state it marked. Fetched when it is opened, under the fact it belongs to.
 */
export function FactPassage({
    documentId,
    versionId,
    factId,
}: {
    documentId: number;
    versionId: number | null;
    factId: number;
}) {
    const t = useTranslations();
    const [passage, setPassage] = useState<Passage | null>(null);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        const controller = new AbortController();

        fetch(documentRoutes.facts.source.url([documentId, factId]), {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
            signal: controller.signal,
        })
            .then((response) => {
                if (!response.ok) {
                    throw new Error(String(response.status));
                }

                return response.json();
            })
            .then((data: Passage) => setPassage(data))
            .catch((error: unknown) => {
                if (!controller.signal.aborted) {
                    setFailed(error instanceof Error);
                }
            });

        return () => controller.abort();
    }, [documentId, factId]);

    return (
        <div className="flex flex-col gap-2 rounded-xl border border-cc-border bg-cc-panel p-4">
            {passage === null ? (
                <p className="cc-caption">
                    {failed
                        ? t(
                              'The passage could not be loaded. Reload the page and try again.',
                          )
                        : t('Loading…')}
                </p>
            ) : (
                <>
                    <span className="text-[13px] font-semibold">
                        {passage.heading || t('(introduction)')}
                    </span>
                    <PassageText passage={passage} />
                    {passage.quote && !passage.exact && (
                        <span className="cc-caption">
                            {t('Marked by the words it shares with the fact.')}
                        </span>
                    )}
                    {passage.sectionId !== null && (
                        <Link
                            href={documentRoutes.show(documentId, {
                                query: {
                                    ...(versionId === null
                                        ? {}
                                        : { version: versionId }),
                                    section: passage.sectionId,
                                },
                            })}
                            className="inline-flex min-h-10 items-center self-start text-[13px] font-semibold underline underline-offset-4"
                        >
                            {t('Whole section')}
                        </Link>
                    )}
                </>
            )}
        </div>
    );
}

/**
 * A passage as it reads: text with the quoted words marked, and tables as
 * tables (scrolling sideways in the narrow column) with the quoted row
 * marked.
 */
function PassageText({ passage }: { passage: Passage }) {
    const text = passage.before + (passage.quote ?? '') + passage.after;
    const from = passage.before.length;
    const to = from + (passage.quote?.length ?? 0);

    // Runs of lines that are either table rows or text.
    const runs: { table: boolean; lines: { text: string; start: number }[] }[] =
        [];
    let offset = 0;

    for (const line of text.split('\n')) {
        const table = line.trim().startsWith('|');
        const last = runs.at(-1);

        if (last && last.table === table) {
            last.lines.push({ text: line, start: offset });
        } else {
            runs.push({ table, lines: [{ text: line, start: offset }] });
        }

        offset += line.length + 1;
    }

    return (
        <div className="flex flex-col gap-2 text-[13px] leading-[1.65] text-cc-muted">
            {runs.map((run, index) => {
                const body = run.lines.map((line) => line.text).join('\n');
                const start = run.lines[0].start;
                const end = start + body.length;

                if (run.table) {
                    // Body rows the quote touches; the first row is the header.
                    const marked: number[] = [];
                    let row = -1;

                    for (const line of run.lines) {
                        if (/^\|(\s*:?-+:?\s*\|)+$/.test(line.text.trim())) {
                            continue;
                        }

                        row++;

                        if (
                            row > 0 &&
                            to > from &&
                            line.start < to &&
                            line.start + line.text.length > from
                        ) {
                            marked.push(row - 1);
                        }
                    }

                    return (
                        <MarkdownTable
                            key={index}
                            markdown={body}
                            compact
                            marked={marked}
                        />
                    );
                }

                if (body.trim() === '') {
                    return null;
                }

                const markFrom = Math.max(from, start) - start;
                const markTo = Math.min(to, end) - start;

                return (
                    <p key={index} className="whitespace-pre-line">
                        {markTo > markFrom ? (
                            <>
                                {body.slice(0, markFrom)}
                                <mark className="rounded-[3px] bg-cc-highlight/60 px-0.5 text-cc-ink">
                                    {body.slice(markFrom, markTo)}
                                </mark>
                                {body.slice(markTo)}
                            </>
                        ) : (
                            body
                        )}
                    </p>
                );
            })}
        </div>
    );
}
