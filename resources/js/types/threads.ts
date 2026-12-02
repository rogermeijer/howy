import type { AnswerRating, MailAttachment } from './interpretations';
import type { DetailedRun } from './runs';

export type ThreadAddress = { name: string | null; email: string };

export type ThreadFeedback = {
    id: number;
    from: string | null;
    rating: AnswerRating | null;
    ratingLabel: string | null;
    note: string | null;
    at: string | null;
};

/** An email of a thread, with what Howy did with it and what people said of that. */
export type ThreadMessage = {
    id: number;
    fromName: string | null;
    fromEmail: string | null;
    to: ThreadAddress[];
    cc: ThreadAddress[];
    receivedAt: string | null;
    contentHtml: string | null;
    /** As its sender laid it out, when it has a layout: for a frame of its own. */
    contentLayout: string | null;
    contentText: string | null;
    /** Of Howy's own: what stands under every answer. */
    contentTail: string | null;
    excerpt: string;
    /** Sent by Howy, from the mailbox. */
    isHowy: boolean;
    /** Yet to be read. */
    awaitsReading: boolean;
    /** Why Howy left it alone, and where it was read already. */
    leftAlone: {
        label: string;
        emails: { id: number; subject: string | null }[];
    } | null;
    runs: DetailedRun[];
    feedback: ThreadFeedback[];
    attachments: MailAttachment[];
    quotes: {
        name: string | null;
        date: string | null;
        dateText: string | null;
        text: string;
        messageId: number | null;
    }[];
    /** The mail of Howy's this one replies to, when it is not in the thread. */
    repliesTo: { kind: string; label: string; sentAt: string | null } | null;
};
