import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * Where on the line an item stands. The line starts and ends at a node, and
 * runs on through the space above an item.
 */
export type TimelinePlace = { first: boolean; last: boolean; gap: number };

/**
 * One item on the vertical line of a thread: an email in full size, or a
 * small line in between. `center` is how far down its node sits.
 */
export function TimelineItem({
    place,
    node,
    center,
    id,
    className,
    children,
}: {
    place: TimelinePlace;
    node: ReactNode;
    center: number;
    id?: string;
    className?: string;
    children: ReactNode;
}) {
    return (
        <li
            id={id}
            className={cn(
                'relative grid scroll-mt-24 grid-cols-[32px_minmax(0,1fr)] gap-x-3 sm:grid-cols-[40px_minmax(0,1fr)] sm:gap-x-4',
                className,
            )}
            style={{ paddingTop: place.gap }}
        >
            {!(place.first && place.last) && (
                <span
                    aria-hidden="true"
                    className="absolute left-[15px] w-0.5 bg-cc-border-strong/70 sm:left-[19px]"
                    style={{
                        top: place.first ? place.gap + center : 0,
                        ...(place.last
                            ? { height: place.gap + center }
                            : { bottom: 0 }),
                    }}
                />
            )}
            <div className="relative flex justify-center">{node}</div>
            {children}
        </li>
    );
}

export type NodeTone = 'quiet' | 'waiting' | 'warning' | 'good' | 'busy';

const tones: Record<NodeTone, string> = {
    quiet: 'bg-cc-border text-cc-muted',
    waiting: 'bg-cc-pending-bg text-cc-pending-fg',
    warning: 'bg-cc-action-bg text-cc-action-fg',
    good: 'bg-cc-decision-bg text-cc-decision-fg',
    busy: 'border-[3px] border-cc-border border-t-cc-accent bg-cc-panel motion-safe:animate-spin',
};

/** The small round node of a line in between. */
export function TimelineNode({
    tone,
    children,
}: {
    tone: NodeTone;
    children?: ReactNode;
}) {
    return (
        <span className="mt-2.5 flex size-6 shrink-0 items-center justify-center rounded-full ring-4 ring-cc-bg">
            <span
                className={cn(
                    'flex size-6 items-center justify-center rounded-full',
                    tones[tone],
                )}
            >
                {tone !== 'busy' && children}
            </span>
        </span>
    );
}

/** Nothing to act on: a dot and a few words. */
export function TimelineDot() {
    return (
        <span className="mt-4 size-3 shrink-0 rounded-full bg-cc-border-strong ring-4 ring-cc-bg" />
    );
}
