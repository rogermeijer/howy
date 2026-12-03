import type { ReactNode } from 'react';
import { useTranslations } from '@/hooks/use-translations';
import { cn } from '@/lib/utils';

/**
 * How a choice looks anywhere on a check page: green is what Howy suggests,
 * ink is what someone chose.
 */
export function pickStyles(picked: boolean, suggested: boolean): string {
    return picked
        ? 'border-cc-ink bg-cc-ink text-cc-bg'
        : suggested
          ? 'border-cc-accent-deep bg-cc-accent-tint text-cc-accent-deep'
          : 'border-cc-border-strong bg-cc-panel text-cc-ink hover:border-cc-ink';
}

/** One of a few things to choose from. */
export function Pick({
    picked,
    suggested,
    disabled,
    onPick,
    children,
}: {
    picked: boolean;
    suggested: boolean;
    disabled: boolean;
    onPick: () => void;
    children: ReactNode;
}) {
    const t = useTranslations();

    return (
        <button
            type="button"
            aria-pressed={picked || suggested}
            disabled={disabled}
            onClick={onPick}
            className={cn(
                'inline-flex min-h-11 cursor-pointer items-center gap-2 rounded-full border-[1.5px] px-4 text-[14px] font-semibold transition-colors disabled:cursor-default',
                pickStyles(picked, suggested),
            )}
        >
            {children}
            {suggested && !picked && (
                <span className="text-[12px] font-medium">
                    {t('suggestion')}
                </span>
            )}
        </button>
    );
}
