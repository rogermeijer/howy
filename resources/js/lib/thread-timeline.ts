import type {
    DetailedRun,
    RunDetails,
    ThreadFeedback,
    ThreadMessage,
} from '@/types';

type Attachment = NonNullable<RunDetails['reading']>['attachments'][number];

export type ThreadItem =
    | { type: 'message'; key: string; message: ThreadMessage }
    | {
          type: 'run';
          key: string;
          run: DetailedRun;
          siblings: DetailedRun[];
          message: ThreadMessage;
      }
    | { type: 'attachment'; key: string; attachment: Attachment }
    | { type: 'reading'; key: string }
    | {
          type: 'left';
          key: string;
          left: NonNullable<ThreadMessage['leftAlone']>;
      }
    | { type: 'feedback'; key: string; feedback: ThreadFeedback };

/** Left out of the knowledge base by someone's judgement, or for want of reading it. */
const leftOut = [
    'ignored',
    'unsupported',
    'too_large',
    'failed',
    'known',
    'rejected',
];

/**
 * A thread as one line in time, oldest first: each email, what Howy did with
 * it right behind it, and what people said of an answer when they said it.
 */
export function threadItems(messages: ThreadMessage[]): ThreadItem[] {
    const feedback = messages
        .flatMap((message) => message.feedback)
        .sort((a, b) => (a.at ?? '').localeCompare(b.at ?? ''));

    const items: ThreadItem[] = [];

    const addFeedback = (before: string | null) => {
        while (
            feedback.length > 0 &&
            (before === null || time(feedback[0].at) < time(before))
        ) {
            const next = feedback.shift()!;
            items.push({
                type: 'feedback',
                key: `feedback-${next.id}`,
                feedback: next,
            });
        }
    };

    messages.forEach((message, index) => {
        // What was said before this email came in stands before it.
        if (index > 0 && message.receivedAt !== null) {
            addFeedback(message.receivedAt);
        }

        items.push({
            type: 'message',
            key: `message-${message.id}`,
            message,
        });

        if (message.leftAlone) {
            items.push({
                type: 'left',
                key: `left-${message.id}`,
                left: message.leftAlone,
            });
        }

        if (message.awaitsReading) {
            items.push({ type: 'reading', key: `reading-${message.id}` });
        }

        for (const run of message.runs) {
            items.push({
                type: 'run',
                key: `run-${run.id}`,
                run,
                siblings: message.runs,
                message,
            });
        }

        for (const run of message.runs) {
            for (const attachment of run.details.reading?.attachments ?? []) {
                if (
                    attachment.decision !== null &&
                    leftOut.includes(attachment.decision)
                ) {
                    items.push({
                        type: 'attachment',
                        key: `attachment-${message.id}-${attachment.index}`,
                        attachment,
                    });
                }
            }
        }
    });

    addFeedback(null);

    return items;
}

const time = (value: string | null) =>
    value === null ? 0 : new Date(value).getTime();
