# Runs

An email is a message and a document is a document. Everything Howy **does** with them is a `Run`
(`App\Models\Run`): what set it off, what it works on, where it stands, what came of it, which steps it took, whom
it waits for and what it cost. A chat or an MCP call will be one more trigger of the same runs.

## The tree

```
Mail ── Run read ─┬─ Run answer ── Answer ── OutboundMail
                  ├─ Run learn  ── Statements      (waits for an administrator)
                  └─ Run learn  ── document version (waits for an administrator)
Upload ───────────── Run learn  ── document version (the same run, without a parent)
```

A run works on **one** thing: a mail with five files is one `read` and five `learn` runs. What a mail and its
documents have to do with each other is in `email_attachments` (one row per attachment: what was decided, and the
version it is) and `document_sources` (one document, several mails).

| Kind     | Does                                                                            | Result                                              |
| -------- | ------------------------------------------------------------------------------- | --------------------------------------------------- |
| `read`   | reads a mail and decides what has to happen                                     | `EmailReading`: how it was read, with what, and why |
| `answer` | answers a question from the knowledge base                                      | `Answer`                                            |
| `learn`  | adds statements (has an `email_id`) or a document (has a `document_version_id`) | `Statement` rows, or the version's content          |

A `link` run finds what is known already about a client, a project or a whole kind (`runs.entity_id`,
`runs.entity_type_id`; see [`entities.md`](entities.md)). It belongs to no mail or document, may wait for someone in a
`confirm_entities` step, and is started anew instead of run again.

A `correct` run holds what a person said is about something else, or is put back, against what holds where it goes
(`knowledge_corrections.run_id`; see "Saying what it is not about" in [`entities.md`](entities.md)). Where something
contradicts it, it waits in a `confirm_correction` step on its own check page. It is not run again: a new answer is a
new run, and replaces one that still waits.

`AnswerQuestion` and `LearnStatements` (`app/Services/Knowledge/Actions`) know nothing of mail: the jobs
`AnswerFromMail` and `LearnFromMail` bring the question or statements and get the result to whoever is due it.

## Where a run stands

`queued → running → action_required | done | failed`, or `cancelled`. `App\Services\Runs\RunLedger` is the **only**
place that changes it. A run's own work comes first (`worked_at`); after that it stands where what it set off
stands: busy, then waiting for a person, then failed, then done. `RunLedger::settle()` works that out for a whole
tree, with its top run locked, so two runs finishing at once never miss each other. Runs replaced
(`superseded_at`) or called off do not count.

**Waiting for someone** is a step (`run_steps`, `RunRecorder::wait()`), not a run: `confirm_publish`,
`confirm_statements` or `confirm_sender_request`, with status `waiting`, who is asked (`asked`, `asked_email`),
through what (`channel`) and how it was settled (`resolution`, `resolved_by_user_id`, `resolved_at`). Only the
administrators are asked, in the app; asking one person by mail is the same step with other values. The approvals
(`ApprovalQueue`) are the runs with a waiting step, one per mail or upload they belong to (a _contribution_, checked and
approved on one page; see `docs/knowledge-base.md`, "Ready for approval"), which is also what
the top bar counts.

`LearnRunFinisher` is the one way out for a document: published → done, new → waits for approval. A failure after
its content is usable (the embed step's `meta.settled`) is a note on the run, not a failed run. `DocumentVersion`
itself only knows whether it is published (`approved_at`) or turned down (`rejected_at`); `displayStatus()` puts
that and its run together for the pages.

## Before a mail is read

A mail Howy does not read gets no run, only `emails.skip_reason` (`EmailSkipReason`). In order, and without a
model call:

1. on arrival (`EmailEligibility` in `StoreGmailMessage`): sent by the mailbox, automated, a sender outside the
   mailbox's rules, or copied by a sender Howy only answers. Imports are never read and have no reason;
2. at the start of `InterpretEmail`: read through another mailbox, nothing new in it, no AI provider.

So a live mail has a reason, a run, or is waiting to be read.

## Reading a mail

`InterpretEmail` → `EmailInterpreter`: attachments are screened and fetched, history that was not read before is
taken as a source, the thread is gathered (`ThreadContext`) and the mail is classified. One transaction writes the
`EmailReading`, the decisions on attachments and the runs that follow. The answer and learn jobs retry on their
own, so a mail is never classified twice because sending failed: an answer that was worded is kept on the run and
sent as it is.

`EmailReading::$decisions` says per thing Howy could have done whether it did and why (`DecisionReason`). A mail can
be both answered and learned from.

**The thread** comes along as context, never as a source: the message replied to in full (`<earlier>`), the rest
newest first as far as `knowledge.mail.thread_max_chars` goes (`<thread>`), older mails by how they were read, each
with what Howy did with it. A correction of a statement nobody decided on yet takes its place (`replaced_by_id`);
of one that was approved it is a conflict. What was turned down in the thread is not proposed again. Mail the rules
told Howy to leave alone, and mail it never read, stays out. Answers come from the knowledge base alone.

Mails of a thread are read in order: a mail waits (released, not failed) for earlier ones that are being read,
answered or learned from, up to `thread_wait_minutes`; not for documents or for people.

**Read once.** Fingerprints are written when learning succeeded (`LearnFromMail`), or after reading when there is
nothing to learn. Had learning failed, a forward must still be news.

## Running again

`RunAgain` (`inbox.runs.rerun`), from a run's sheet, the inbox or a document's runs, for administrators. Always a new run; the old one
stays as history with its steps. What it changes:

- A read run: the mail is read again whole. Its documents move along to the new run. What was learned stays, and can
  still be decided on, until the new reading learned something (or turned out to have nothing to learn).
- Decisions stay decided: a statement that says the same (`content_hash`) keeps its approval or rejection and the
  sender's request about it. A file that was turned down is the exception: reading its mail again, or running its own
  run again, fetches it and puts it before a person once more.
- A document: steps and batches of the old run stop (`WithinRun`, `PollKnowledgeBatches`). What reads the same keeps
  its summary and facts, so it costs next to nothing; reading it anew is asked for on purpose, from the document's
  menu (see "Processing again" in `docs/knowledge-base.md`).
- A reply is sent once per mail (`ThreadReplier`, with the mail locked): one that went out, or waits for its
  mailbox, is never written again. One that was held back or failed may go.

## Working on a run

A job that does a run's work implements `WorksOnRun` and has the `WithinRun` middleware: it skips a run that was
replaced, and makes the run current (`CurrentRun`), so `AiGateway` records every call with its `run_id`, a search's
embedding included. `CurrentRun::during()` hands the outer run back, as `Tenancy::for()` does.

Jobs carry the run **id**. In `KnowledgeJob` and `InterpretEmail` what was added later is a plain property, not a
promoted one: a job queued before it existed must still unserialise.

`php artisan runs:resume` queues what waits to be worked on again, after the queue was emptied.

## Pages

**The inbox is where what Howy did is shown** (`InboxController`, `pages/inbox.tsx`), to everyone in the account. One
card per conversation (`InboxConversations`), newest first: the runs nothing else set off are the base, grouped by what
they are about: an email thread (`t:`), an uploaded document with all its versions (`d:`), finding what is known about
one client, project or kind (`e:`, `k:`), or a run of its own such as a correction (`r:`). Mail without a run stands in
its thread: one waiting to be read always, one Howy left alone (`emails.skip_reason`) only with _Also what led to
nothing_, which also shows runs that came to nothing. The grouping selects from scoped builders, never from a tenant
table. `InboxRows` says per card who it is from, what it is about (chips; none is the whole organisation; a correction
underway shows from where to where), the latest run with what it set off plus anything else of it that waits or failed,
and what to do: _Check_ (admins) or _Look at it_, _Run again_ (admins). `RunClaims` says for whom a run learned or
answered ("5 for Acme, 1 for the whole organisation · 1 exception to a rule of the whole organisation") and which names
nobody placed yet; those show as dashed chips on the card and the thread, until the check page settles them. Filters: status (with _Waits for you_ and
_Failed_ as quick ones), kind, trigger, source and, while entity awareness is on, what it is about.

**A run in a timeline opens to the basics** (`RunBrief`): how a mail was read and what followed, what was answered, for
whom something was learned, and what to do. **Everything about a run is in a sheet** (`RunSheet`, `components/runs/run-sheet.tsx`) over the timeline it belongs
to, opened by _All details_ or by `?run=` in a link: the steps, what it cost and the runs before it. `RunDetails` adds
what is behind each run: the mail as it came in, how it was read and the model's own reasoning
(`email_readings.reasoning`, `answers.reasoning`), the sources cited and the ones found but left out
(`answers.considered`), statements with their verdict, contradictions of a document, the reply, and, for super-admins
only, the model calls per step and what they cost. Nobody else sees anything of the AI behind a run: errors that tell
of it read "Processing failed." (`RunError`). Runs moved over from before runs existed have their result, not their
steps or reasoning. The prompts themselves stay in the super-admins' log. The sheet slides in from the right (320 ms,
`cubic-bezier(.32,.72,0,1)`), leaves faster (220 ms); with reduced motion it only fades (`cc-sheet` in `app.css`).

**What is not a thread has a timeline of its own** (`inbox.runs.show`, `InboxRunController`, `pages/inbox/run.tsx`):
each version of a document and the runs on it, or the runs that found what is known about one, or a correction; with
what it is about and the runs it replaced. A mail's run leads to its thread with the sheet open. `/activity` and
`/activity/{run}` redirect there. A document's _Processing_ tab shows its own runs as well. Open pages follow the `runs`
topic.

**A thread is a timeline** (`emails/show`, `resources/js/lib/thread-timeline.ts`): the emails in full size, and in
between, as small lines, what Howy did with each (`ThreadRuns::runs()`), what it left alone, and the feedback on an
answer at the time it was given (`ThreadRuns::feedback()`). Feedback will be a run of its own, and stands where a run
would. Oldest first, or newest first as whoever looks prefers (kept in their browser).

**A reply of Howy's is an email of the thread** (`emails.sent_mail_id`, `EmailSource::Sent`). `HowyMailer` hands it to
`SentMails` as it goes out, made from the mail log in the words of its text part, without the links that are for the
recipient alone. Fetched from Gmail later, an import finds it by its Gmail id and it stays one email. It is never
read (`EmailSkipReason::OwnMail`) and is no source. Howy's own mails (welcome and the like) stay out of the inbox.

**A mail with a layout of its own** (a table or a background colour) is shown as its sender laid it out, made on the spot
from the stored HTML (`EmailContentExtractor::layout()`) and shown in a sandboxed frame without scripts (`MailFrame`).
Its styles load nothing, and images only come from the mail itself; the frame's content policy holds the same line.
Every other mail reads in our own type.
