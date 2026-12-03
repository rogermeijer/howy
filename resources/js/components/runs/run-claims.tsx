import { cn } from '@/lib/utils';
import { useTranslations } from '@/hooks/use-translations';
import type { RunClaims } from '@/types';

type Translate = ReturnType<typeof useTranslations>;

/**
 * For whom a run learned or answered, in a few words: "5 for Acme, 1 for the
 * whole organisation · 1 exception to a rule of the whole organisation".
 * Null when there is nothing to say.
 */
export function claimsText(
    claims: RunClaims | null | undefined,
    t: Translate,
): string | null {
    if (!claims) {
        return null;
    }

    if (claims.for.length > 0) {
        return t('for :names', { names: claims.for.join(', ') });
    }

    const about = [
        ...claims.about.map((group) =>
            t(':count for :name', {
                count: group.count,
                name: group.names.join(' & '),
            }),
        ),
        ...(claims.organisation > 0
            ? [
                  t(':count for the whole organisation', {
                      count: claims.organisation,
                  }),
              ]
            : []),
    ];

    const notes = [
        claims.exceptions === 1
            ? t('1 exception to a rule of the whole organisation')
            : claims.exceptions > 1
              ? t(':count exceptions to rules of the whole organisation', {
                    count: claims.exceptions,
                })
              : null,
        claims.conflicts === 1
            ? t('1 contradicts what is known')
            : claims.conflicts > 1
              ? t(':count contradict what is known', {
                    count: claims.conflicts,
                })
              : null,
    ].filter(Boolean);

    const text = [about.join(', '), ...notes].filter(Boolean).join(' · ');

    return text === '' ? null : text;
}

/**
 * Names nobody placed yet: who they are is asked on the check page.
 */
export function UnplacedChips({
    names,
    className,
}: {
    names: RunClaims['unplaced'];
    className?: string;
}) {
    const t = useTranslations();

    return names.map((name) => (
        <span
            key={name.name}
            title={t('Who this is is asked on the check page.')}
            className={cn(
                'inline-flex min-h-7 items-center gap-1.5 rounded-full border-[1.5px] border-dashed border-cc-pending-fg bg-cc-panel px-2.5 text-[12px] font-semibold text-cc-pending-fg',
                className,
            )}
        >
            {name.name}?
            <span className="font-medium">
                {name.guess
                    ? t('perhaps :name', { name: name.guess })
                    : t('who is this?')}
            </span>
        </span>
    ));
}
