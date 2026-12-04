# Knowledge base

Documents — uploaded, or shared as mail attachments — become a searchable, source-traceable knowledge base per
account: sections, chunks with context lines and embeddings, summaries, facts and a folder tree. Mail adds
statements, and history too long to read as a mail is filed as a document too. Nothing is searched until an
administrator approves it, and nothing is read twice. The design and its trade-offs are in
[`plan-kennisbank.md`](plan-kennisbank.md) (Dutch); this page is how it works and how to run it.

**Formats** (`App\Enums\DocumentFormat`): PDF (poppler); docx, pptx, xlsx, odt, rtf, csv, tsv, html and
markdown (pandoc's readers, one JSON AST for all); plain text (no tool); png, jpeg, webp and gif (read by the
vision model, `ImageInterpreter`, step `image_read`). Old binary Office files (.doc, .xls, .ppt) are refused.

## Pipeline

Every file enters through `DocumentIntake` — an upload (`DocumentUploader`) and a mail attachment
(`MailAttachments`) alike — which stores it and queues `ProcessDocumentVersion`, one chain on the `knowledge`
queue (mail is read, answered and learned from on the `mail` queue, so it never waits behind a document). It is a run ([`runs.md`](runs.md)), and every step writes a `run_steps` row (the inspector's _Processing_
tab).

| Step                | Job                                                  | Does                                                                                                                                                                                                                                                            | Without AI key                            |
| ------------------- | ---------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------- |
| extract             | `ExtractDocumentText`                                | poppler (`pdftohtml -xml`) / pandoc (`--to=json`) → blocks, stored as `*.extracted.json`; scanned pages cut out with qpdf and read by the LLM (with `KNOWLEDGE_OCR=tesseract` by Tesseract first); an image read by the vision model; `text_sha256` of the text | scanned pages stay unread; an image fails |
| place               | `PlaceDocumentVersion`                               | for a version waiting for approval: same text known → mapped (mail) or hinted (upload); a mailed file sharing sections or its name with a live document becomes its next version; decoration turned down                                                        | same                                      |
| structure           | `BuildDocumentStructure`                             | section tree, `SectionMatcher` against the previous version, `StructuralChunker`; reuses context + embedding of identical chunks                                                                                                                                | same                                      |
| contextualize       | `ContextualizeChunks`                                | one context line per chunk, groups of 16 sent together, with the whole document as cached prefix (`KNOWLEDGE_CONTEXT_LINES=off` leaves them out)                                                                                                                | skipped                                   |
| embed               | `EmbedChunks`                                        | `text-embedding-3-large` @ 1024 dims; then swaps this version in (`is_current`) → **searchable**                                                                                                                                                                | skipped, searchable by full text          |
| enrich              | `EnrichDocumentVersion` (+ `CollectEnrichmentBatch`) | carries over unchanged sections; a short section is its own summary; summary + facts per section, asked right away and several at a time (or via the Batch API)                                                                                                 | skipped → ready                           |
| topics, embed_facts | `FinishEnrichment`                                   | document summary, folder tree / filing, fact embeddings → **ready**; queues `RefreshTopicSummaries`                                                                                                                                                             | —                                         |
| entities            | `FinishEnrichment`                                   | what the document and each fact are about (`DocumentEntities`), when the account keeps track of that; before anything is compared                                                                                                                               | skipped                                   |
| reconcile           | `FinishEnrichment`                                   | waiting for approval: each new fact against other documents and mail (`FactReconciler`)                                                                                                                                                                         | —                                         |
| fit                 | `FinishEnrichment`                                   | waiting for approval: the document as a whole against what the knowledge base is about (`DocumentFit`) → **review**                                                                                                                                             | —                                         |

A failing AI step never makes a document unfindable: context lines and embeddings give up after the last
attempt and the chain continues; once a version is embedded, a later failure leaves it usable (searchable when it is
published, reviewable when not) with the error on its run.

**What one fact is** (`SectionEnricher`): one thing said of one subject, that someone would look up or that could
change while the rest stays. A rule goes with its conditions and exceptions, a list is one fact that names every item,
a table row one fact that says all the row says; a new fact starts where another party gets the duty or another
matter begins. Asked to split every "and", the model made a fact of each cell and each list item: 26 from a table of
eight departments, some 3,200 from six documents, each one embedded, held against what is known and put before a
person. Measured on a handbook and a contract (twice each): 685 facts became about 380 and 299 about 160, with every
number the finer facts held still there and more of the source text covered by quotes (94% against 88%). The calls
themselves get little faster (a fifth less output); what follows them has half as much to do. Facts made before
stay as fine as they are until their document is interpreted again.

A context line is written in the document's own language, and the request says which (`Write in: …`): left to
tell from the text, a model once wrote a group of an English contract's lines in Spanish.

**Processing again** (`DocumentRuns::start()`) is a new run that pays only for what was not there yet. The sections
are built anew, and one that reads the same as before (same `content_hash`) keeps its summary, its folders and its
facts, as its chunks keep their context line and embedding (`SectionReuse`): a second reading would say the same in
other words, next to what is there. Only a section that reads differently, or was never summarised, is asked about;
what the version stated in a section that is gone, or in none (left by an earlier run), makes way
(`FactSources::vacate()`: stated elsewhere too it stays, cited from there; else it expires; only proposed, it goes).
A document marked as a core document since is read for its facts.

**Interpreting again** (_Interpret again_ in a document's menu, `afresh` on `documents.reprocess`) is asked for on
purpose: every section is read anew and what was there makes way in the same manner. A section with a fact a person
set aside, tied to a client or project by hand or corrected keeps what it has, so nothing decided comes back
undecided. It is a flag on the jobs, not on the run: a run that is resumed carries on with what is there.

What the pages show (`DocumentVersion::displayStatus()`): `queued → extracting → structuring → contextualizing →
embedding → enriching → ready` for a version that is already published (processed again), and `… → enriching →
review` for a new one; `failed` (protected, oversized or empty files fail once, without retries) and `rejected`. It
is put together from the version (`approved_at`, `rejected_at`) and its run; neither is stored anywhere else.

## Ready for approval

Every new version — uploaded or mailed — is processed in full and then waits (a `confirm_publish` step): its chunks are not
current and its facts stay `proposed`, so nothing of it is searched. `documents.current_version_id` is the
**published** version; a new version of a live document leaves the old one answering until it is approved.

**The check page.** What one mail or upload brought is checked on **one** page, `knowledge/approvals/{run}`
(`knowledge.contributions.show`, `ContributionController`, `pages/knowledge/contribution.tsx`), and nowhere else. It is
known by the run at the top (reading the mail, or learning from the upload); any other run of it, replaced ones too,
leads there. _Ready for approval_ (`knowledge.approvals`) is a list of links; the document's page, the thread and
the inbox say that something waits and link to it. Everyone in the account reads the page, its administrators decide. The
top bar's count and the banner on the knowledge page count the mails and uploads something of waits
(`ApprovalQueue`, `knowledge.awaitingApproval`, admins only).

`App\Services\Knowledge\Review\Contribution`:

- `Contributions` finds what belongs to one: the mail's text (by mail, since an earlier reading's statements wait on
  until the new reading learned something), its documents, and an attachment added by hand to a mail Howy did not read.
- `ContributionClaims` works out what each claim comes to. **Howy suggests, a person's choice goes before it, and only
  where both are missing must someone choose**: a flagged statement and a section that does not belong are left out, a
  misfit is left out as a whole, the conflict check says which side holds (`statements.holds`,
  `knowledge_facts.review_holds`: `new`, `known`, or null when it cannot tell). Choices are saved as they are made
  (`statements.choice`, `knowledge_facts.review_choice`, `document_versions.review_choice` and `left_out`) and approve
  nothing. Everything against one known fact is one choice, also a claim of the mail against its own document; the same
  claim in both is shown once and left out of both; of two versions of a document only the newest can go in.
- `ContributionReview` approves the whole: text before documents, in one transaction, all of it or nothing. The page
  sends the fingerprints of what it showed (`seen`); when something is different by then, nothing is decided. Leaving
  out a whole document is confirmed, because its file goes. What is still being processed is not touched, and follows
  on the same page.
- What is about one client or project does not contradict a rule of the whole organisation: it is an exception, shown next
  to the rule and added like anything new ([`entities.md`](entities.md)).
- `ClaimRelease`: what was "already known" only from something that is turned down, or contradicted it, stands on its
  own from then on and waits; also when that was another mail or upload.

A fact opens where the document says it (`knowledge.documents.facts.source`, `FactPassage`): the section's passage with
the words marked — the `quote` the enricher copied from the section, kept only when it really stands there; for facts
from before quotes, the sentence sharing the most names and numbers with the fact. A fact left out is not added; the
text it stands in is still found. A **section** left out is not found either: `document_versions.left_out` keeps its
content hash, `makeCurrent` and processing again leave its chunks out of search, its facts are not taken again, and the
next version has it left out as a suggestion.

`DocumentReview::approve` publishes in one transaction: chunks swap (`DocumentVersion::makeCurrent`), the
previous version hands over (`SectionEnrichment::handOver`: unchanged facts move, the rest expire and are
superseded), facts become `core` (core document) or `supplementary`, a contradicted fact expires — unless the
known one is kept, then the new fact goes. Only a fact that still waits replaces anything. An older draft of the same document is turned down; a newer one is
processed again against what is now live. `reject` removes everything the version brought but keeps the row
with `rejected_at` and its run, so the same file sent again is recognised. A document with only rejected versions is not listed.

**Turning down goes for that time.** A file a person turned down (`DocumentVersion::wasTurnedDown`) is put before them
again when someone means it: it is mailed to Howy itself, its mail or its own run is run again, an administrator
presses _Process it anyway_ (thread, a run's sheet, check page), or it is uploaded. Only copied along, it stays out, and says
so: "Rejected before by … on …", never "already known" (`EmailAttachment::standing`). `DocumentIntake::takeInAgain`
brings the same version back with its file, fetched from the mailbox, in a new run; the runs it had stay, so who turned it
down can still be seen, also while it waits again. What Howy left out by itself (it has a `rejection_reason`: decoration,
an older draft) only comes back by hand. Without the mailbox, uploading is what is left.

## What it is about, and what belongs in it

**The profile** (`knowledge_profiles`, one row per account, `KnowledgeProfileWriter`) says in a few sentences whose
knowledge base it is and what it covers. Everyone sees it in _Settings_, where an administrator chooses who keeps it up
to date (`knowledge-profile-section.tsx`); it is in one of two states:

- **kept by Howy** (`origin = ai`, the default): `KnowledgeProfiler` (step `knowledge_profile`) writes it from the
  top folders' overviews, the summaries of published documents and the newest approved facts from mail, changing only
  what the material now shows differently. Never from what still waits, so a document that does not belong cannot
  shift what it is judged by. `RefreshKnowledgeProfile` runs after the folder overviews were refreshed, a published
  document was removed, a statement was approved or the language changed; the same material (`input_hash`) costs no
  call.
- **written by an administrator** (`origin = manual`): Howy never changes it, also not in another language, so it stops
  growing along and an outdated text makes Howy flag what does belong. Taking it over is therefore confirmed. Handing it
  back has Howy write it anew, not from the administrator's words.

Knowledge bases from before it existed: `php artisan knowledge:profile {account} [--judge]`.

**The judgement** (`DocumentFit`, `DocumentFitJudge`, step `document_fit`). The fact check cannot tell that a document
was shared by mistake: what another organisation says about itself contradicts little, it is about something else. So a
version waiting for approval is held as a whole (its summary, sections and contradictions, and the document it would
replace) against the profile, the folders and the published documents. `document_versions.fit` keeps the verdict
(`KnowledgeFit`: `fits`, `doubtful`, `misfit`), the reason and which sections do not belong. The mail it came with has
no say: "our privacy policy" is no evidence. With no profile, nothing is judged; a call that fails leaves the document
reviewable without it. A new or changed subject of the organisation itself is no reason for doubt.

It suggests and decides nothing: on the check page a misfit has "leave out" filled in, and so have the sections that do
not belong of a document that otherwise fits or may fit; someone can take them in. A doubt or misfit is also shown in
the approvals, at the attachment in the thread, on the document and on the run. When the profile changes, what waits is
judged again. The mail classifier gets the profile too, as context: it sets aside an
attachment that beyond doubt has nothing to do with the organisation, and flags a statement about another one.

## Knowledge base language

Each account builds its knowledge base in one language, `accounts.knowledge_locale` (`KnowledgeLanguage`),
separate from its default interface language and, for a new account, the same until someone sets it.
Everything Howy writes itself is in it, whatever language the source is in: section and document summaries,
facts, folder names and folder summaries, statements from mail, and a conflict's explanation. A fact is
searched with that language's configuration (`search_config`). So the same claim in a Dutch and an English
document is one claim, and is recognised as known.

What stays in its own language: the document's text, its chunks and their context lines (search and citations
quote the source, with the document's own search configuration); answers and replies to mail, in the
sender's language; each user's interface language.

**Changing it** (_Settings → Knowledge base language_, admins, confirmed) queues `TranslateKnowledge`:
`KnowledgeTranslation` puts what is in another language into the new one with `KnowledgeTranslator` (step
`translate`, `translation.group_size` entries per request): facts per document or mail (told by their text, or
for a mail of a few statements by the language they were searched in), with their subject labels, new
`content_hash`, `search_config` and embedding; the statements of mails waiting for approval along with them;
section and document summaries per document; folder names, descriptions and summaries. Facts that then say the
same thing word for word become one fact with all their sources, and versions waiting for approval are checked
again. For knowledge built before there was one language: `php artisan knowledge:translate {account}
[--folders] [--queue]`. Safe to rerun.

A document's language is chosen at upload. A mailed file has nobody to choose it, and the mail's language is no
guide (a Dutch mail carrying an English handbook), so the placement step reads it from the text
(`TextLanguage`: the share of common words per shipped language; too little text or a mix is left alone).

## Sources of a fact

A fact is one claim, stated in as many places as say it (`knowledge_fact_sources`, `FactSources`): a section of
a document, or a mail. Its own source columns on `knowledge_facts` stay its primary source, the place it is cited
from; every source, that one included, is a row, recorded when the fact is made. Each row keeps the title it had,
so a removed document can still be named.

- **Approving a document**: a new fact found already known (`review_verdict = duplicate`) is not added again; the
  version becomes one more source of the known fact. Only a fact that counts already takes sources on; one still
  waiting elsewhere is not relied on, and the document keeps its own.
- **Mail**: a statement that is already known adds the mail as a source of the known fact right away. It changes
  nothing that is known, so it waits for nobody.
- **A new version**: what its unchanged sections state moves along, and so does what a changed section says word
  for word again (same `content_hash`, `SectionEnrichment::carried`): that fact keeps its identity in the new
  section, its repeat goes, and the fact check skips it. Every other source in the previous version goes; a fact with no other place left expires (its sources kept as history), one stated elsewhere stays and is
  cited from there (`FactSources::promote`). The review panel shows this before anyone decides, from the same
  plan approval executes (`FactSources::handOverPlan`): "Expires on approval", per section (removed or changed,
  with the new fact that replaces it: the same words, else the same subject), and "Stays, stated elsewhere too".
- **Removing a document** is a choice about its facts, made in the remove dialog (no default; the request is
  refused without one). It shows how many facts are stated only there (`knowledge.documents.removal`). A fact
  stated elsewhere too always stays, cited from there. One stated only there is kept ("keep": it keeps counting
  and names the removed document) or removed ("remove"). Proposed and expired facts go with the document either
  way (`FactSources::release`).
- **Ignored**: what someone said does not belong here, a fact (`FactStatus::Ignored`) or a whole document
  (`documents.ignored_at`). It is kept and shown with who and when, but counts nowhere: not searched, not answered
  from, not held against what comes in, not in summaries or the profile. Use `FactStatus::live()` for what counts and
  `gone()` for what does not; a test refuses a new `'!=', FactStatus::Expired`. Ignoring a document takes its passages
  out of search (`makeCurrent()` keeps them out, also when processed again) and the facts only it states
  (`FactSources::onlyIn`), marked `ignored_with_document`; a fact stated elsewhere too still holds. Putting back is a
  correction that is judged first (`IgnoredKnowledge`, `KnowledgeCorrections::restore`). A new version of an ignored
  document waits like any other, with "leave out" filled in; approving it takes the document and what it took along back
  in.
- **Pages**: a folder lists every fact stated in its sections; a section in the inspector lists what it states,
  with the other places as "Also in"; search shows the cited source and how many more there are.

## Read once

Nothing is processed or added twice. Each unit has a fingerprint, and what is known is context, never a source:

| Unit              | Fingerprint                                                                                    | When it was seen before                                                                                                       |
| ----------------- | ---------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------- |
| file              | `document_versions.sha256` (rejected ones included)                                            | an upload is refused; a mail is added as one more `document_sources` row, nothing is processed; turned down before: see above |
| file content      | `document_versions.text_sha256`                                                                | a re-exported copy by mail is mapped to the existing version; an upload gets a hint                                           |
| document          | section `content_hash` overlap (≥ `placement.min_section_overlap`) or the file name's stem     | a mailed file becomes the next version, so only what changed is processed and reviewed                                        |
| mail message      | `message_id_header` across the account's mailboxes                                             | the same mail in a second mailbox is not read again (`skip_reason`)                                                           |
| paragraph / quote | `email_fingerprints` (normalised: letters and digits only, per paragraph and whole message)    | left out of the text the classifier gets; a mail with nothing new makes **no AI call**                                        |
| statement         | `content_hash`, then the nearest facts — published and **pending** — via `FactConflictChecker` | `duplicate` (not proposed again) or `conflict` (shown side by side)                                                           |

`MailNovelty` splits a mail into its new text (paragraphs read before replaced by `[…]`), known quotes
(context) and unseen quotes (a source). Fingerprints are written once what a mail says was learned (`read`), when history is
taken from (`statements`) or filed (`document`), and for every reply Howy sends (`reply`), so its own answers
quoted back are not news. Forwarded-as-attachment mails (message/rfc822) come along as quotes with their
Message-ID. Mail read before fingerprints existed: `php artisan emails:fingerprint`.

## Data

All tables carry `account_id` and use `BelongsToAccount`. Polymorphic columns use the morph map in
`AppServiceProvider` (`document_version`, `document_section`, `knowledge_fact`, `knowledge_topic`, `email`, …);
chunks and facts have a `source` so mail-derived knowledge can share the same index later.

- `knowledge_chunks.search_vector` and `knowledge_facts.search_vector` are generated `tsvector` columns from a
  per-row `search_config` (`dutch` / `english`, from the document language).
- `embedding` columns are `vector(1024)` with partial HNSW indexes (`WHERE is_current`, `WHERE status <> 'expired'`).
  The dimension is `config('knowledge.embeddings.dimensions')`; changing it needs a migration plus
  `php artisan knowledge:reembed`. Changing only the model needs just the command.
- `knowledge_topics.path` is an `ltree` of ids (`12.45.88`): subtree queries are `path <@ '12.45'`. Depth is at
  most `knowledge.topics.max_depth` (3), enforced by a check constraint and by `TopicTree`.
- What knowledge is about, a client or a project, is in `entity_links`: see [`entities.md`](entities.md).

## Search

`KnowledgeSearch` (`HybridKnowledgeSearch`) ranks current chunks twice — pgvector cosine distance (with
`hnsw.iterative_scan` and a minimum similarity of `knowledge.search.min_similarity`; a hit only the vector
search found must also clear `min_similarity_vector_only`, 0.45) and full text (OR of the
question's words, `ts_rank_cd`) — and fuses the ranks with reciprocal rank fusion (k = 60). Hits widen to their
whole section when it fits, else to the hit and its neighbours, until `maxTokens`. Facts are ranked the same
way and count against the budget first. Filters: document type, effective date, fact status, folder subtree, and what it
is about ([`entities.md`](entities.md)).

**Tenancy**: the query is built only from `KnowledgeChunk` / `KnowledgeFact` Eloquent builders, so the account
scope is in every subquery; the fusion step selects from those subqueries, never from a table. Raw SQL
fragments only use literal table names (PHPStan enforces literal strings).

From the terminal: `php artisan knowledge:search {account} "question" --tokens=1500`.

## AI

Everything goes through `App\Services\Knowledge\Ai\AiGateway` (laravel/ai): it checks a provider is
configured, picks the model and the provider per step from `config('knowledge.llm')`, and records every call in
`ai_usage_records` (tokens, tokens read from and written to the prompt cache, estimated cost per account and step, plus the agent, latency,
outcome — failed calls too — the run it was for and, for mail, the provider thread). What was sent and received goes, encrypted,
into `ai_call_payloads`; `knowledge:prune-ai-payloads` (daily) deletes those after
`AI_LOG_PAYLOAD_RETENTION_DAYS` (30), while the usage records stay for cost analysis. Super-admins read both
at `/admin/ai`, across accounts, through `App\Services\Admin\AiUsageLog` (the sanctioned exception in
CLAUDE.md rule 5). Prices in `knowledge.pricing` also match dated snapshots (`gpt-6-luna-2026-…`). Agents live in
`app/Services/Knowledge/Ai/Agents`. The Batch API runs through `OpenAiBatchRunner` (plain HTTP; laravel/ai has
no batch support).

**Several calls at once.** A document is mostly one call per section, per group of chunks and per group of
facts, and none of those needs another's answer. `AiGateway::structuredMany()` sends them together,
`KNOWLEDGE_LLM_CONCURRENCY` (8) at a time, through `OpenAiResponses` (the Responses API over plain HTTP, the same
request laravel/ai would send); the results are applied in the order of the document. A request that is turned
down for too many at once (429) or a fault on their side is asked once more, on its own; any other failure is
that request's alone. With `KNOWLEDGE_LLM_CONCURRENCY=1`, or for a step at another provider, the same calls go
one after another through laravel/ai.

**Not asked per fact what a document already says.** What a document is about is one request for the whole of it
(`EntityLinker`), without its facts: a fact is about what its section is about, and that is what the document is
about unless the model named the section. Asked fact by fact it was five requests in a row and 13,000 tokens of
answer for a document of 300 facts, and not one fact ever came out elsewhere than its document; see "Recognition" in
[`entities.md`](entities.md).

**A call that hangs.** One call gets `KNOWLEDGE_LLM_TIMEOUT` (90) seconds, where the slowest that ever answered took
20; a page read as an image gets five minutes. A connection that never answers is asked once more by the gateway
itself, and logged as failed, before the job starts over. A job that does start over does not pay twice:
`FinishEnrichment` skips the steps of its run that succeeded and keeps a document summary whose input did not change.

**The prompt cache** (`PromptCache`). From GPT-5.6 on OpenAI caches a prompt up to a _breakpoint_, and left alone
it puts one at the end of every request: a write, at 1.25 times the input price, of a prompt no later request
repeats, while a shared start _inside_ one message is never read back. So every request goes out in explicit
mode, which writes nothing on its own, with a breakpoint only where the same text really returns: after
instructions long enough to be cached (1,024 tokens: the mail classifier's), and wherever a prompt carries
`PromptCache::MARK`: after the document every context-line request of a version starts with. Requests laravel/ai builds get the same treatment on their way out (a
global HTTP middleware). Requests sent at the same moment all miss a cache none of them has written yet, so
`structuredMany(sharedStart: true)` sends the first alone. `KNOWLEDGE_PROMPT_CACHE_EXPLICIT=false` turns it all
off; a model that does not know breakpoints gets the text alone.

**How much an agent thinks** is set per agent in `knowledge.llm.effort` (`low` for the ones that only rewrite
what they are given: summaries, context lines, translation, sorting mail). Measured with `knowledge:replay`
before it was set: a folder overview at `low` is as close to the kept one as at `medium` (0.93 against 0.94) for
half the output tokens and half the time. The conflict check is left as it was: at `low` its verdicts stay
(95% equal against 97% for a plain rerun) but its explanations do not.

**Another provider for a step.** `KNOWLEDGE_PROVIDER_<STEP>` with `KNOWLEDGE_MODEL_<STEP>` moves one step to
any provider in `config/ai.php`, e.g. `KNOWLEDGE_PROVIDER_CONTEXT=ollama` and `KNOWLEDGE_MODEL_CONTEXT=<a model
Ollama serves>` (`OLLAMA_URL`), or `openai-compatible` for vLLM or a European host of open models. A provider on
our own machines needs no key (`knowledge.llm.keyless_providers`). Every agent returns strict JSON by schema, so
the model must be able to. Run `php artisan knowledge:replay <step> --provider=… --model=… --noise` first: it
shows what the move does to the outcome, on calls that were really made. Embeddings move apart
(`KNOWLEDGE_EMBEDDING_PROVIDER`, `KNOWLEDGE_EMBEDDING_MODEL`); a model of 1,024 dimensions fits the column, and
every vector has to be made again (`knowledge:reembed`), since vectors of two models cannot be compared.

What leaves the application: document text (and, for scanned pages, those pages), images shared as documents,
attachment file names, what the knowledge base is about, earlier mails of a mail's thread as context, and the senders' names and dates of those and of
quoted history (addresses masked), and, while it keeps track of clients and projects, the kinds with what the account wrote of them, the names, other names and
descriptions of the ones a text may be about with a few of their facts, what people said before of a name, and the mail's date
— never their mail domains, addresses or codes, account or
user names, ids or addresses. `OPENAI_STORE=false` is the default.

| Setting                                                  | Default                                             |
| -------------------------------------------------------- | --------------------------------------------------- |
| `OPENAI_API_KEY`                                         | — (without it: extraction + full-text search only)  |
| `KNOWLEDGE_ENRICHMENT_MODE`                              | `sync` (`batch`: the Batch API, up to a day)        |
| `KNOWLEDGE_ENRICHMENT_BATCH_FROM`                        | `0` (never; else from this many sections: batch)    |
| `KNOWLEDGE_ENRICHMENT_VERBATIM_TOKENS`                   | `80` (a section this short is its own summary)      |
| `KNOWLEDGE_LLM_CONCURRENCY`                              | `8` (calls of one step sent together)               |
| `KNOWLEDGE_LLM_TIMEOUT`                                  | `90` (seconds one call may take)                    |
| `KNOWLEDGE_SUMMARY_DELAY`                                | `180` (seconds the overviews wait for more changes) |
| `KNOWLEDGE_PROVIDER_*`                                   | — (a step at another provider)                      |
| `KNOWLEDGE_EFFORT_*`                                     | see `knowledge.llm.effort`                          |
| `KNOWLEDGE_PROMPT_CACHE_EXPLICIT`                        | `true`                                              |
| `KNOWLEDGE_CONTEXT_LINES`                                | `llm` (`off` leaves them out)                       |
| `KNOWLEDGE_OCR`                                          | — (`tesseract`: read scans locally first)           |
| `KNOWLEDGE_MODEL_*`                                      | `gpt-6-luna` for every LLM step                     |
| `AI_LOG_PAYLOADS`                                        | `true` (keep what was sent, encrypted)              |
| `AI_LOG_PAYLOAD_RETENTION_DAYS`                          | `30`                                                |
| `KNOWLEDGE_PDFTOHTML`, `…_PDFINFO`, `…_QPDF`, `…_PANDOC` | the bare command name                               |
| `KNOWLEDGE_MAIL_ATTACHMENTS`                             | `true` (read attachments of mail to a mailbox)      |
| `KNOWLEDGE_MAIL_ATTACHMENT_MAX_KB`                       | `25600` (Gmail's own limit)                         |
| `KNOWLEDGE_MAIL_ANSWER_MIN_CONFIDENCE`                   | `0.75` (answer a question only this sure)           |

## Mail to a mailbox

Every mail to a connected mailbox is stored; a new one is read and acted on, in one of two roles. Whether it is read
at all comes first (`EmailEligibility`, see "Before a mail is read" in [`runs.md`](runs.md)): push or poll only
(never an import), not from the mailbox itself, not automated (`Auto-Submitted`, `Precedence:
bulk|list|junk|auto_reply`, `List-Id`), and only from a sender the mailbox's rules let Howy do something with
(`Mailbox::access()`, see "Sender rules" below). Anything else keeps its reason (`emails.skip_reason`) and nothing
more. What Howy may do with the sender goes with the job as it was when the mail arrived, and is kept on the reading
(`sender_access`). The role follows where the mailbox is:

- **addressed** — the mailbox is in `To` (with or without others): Howy is asked. It answers a question when the
  answering model is at least `knowledge.mail.answer_min_confidence` (0.75) sure, to the sender, copying in
  everyone else on the mail the rules accept (reply to all). A less sure answer is kept on the mail as `unsure`,
  not sent. Information is filed; a conflict is explained to the sender. When the mailbox is the only address in
  `To`, the sender expects Howy to act, so the classifier is told so (the one piece of envelope it gets) and a
  request ("write a paragraph about …", summarise, explain) counts as a question, answered in the form asked for.
  Thanks and out-of-office mail stay `other`, unanswered.
- **copied** — the mailbox is in `Cc` (or blind-copied, or reached through a group): Howy listens. It answers
  nothing and writes to no one. What people say in the thread is filed as information, read with the message
  it replies to (`In-Reply-To`, else the quoted text) so that "yes, up to three days" becomes a claim of its
  own. A conflict is flagged, without a mail.

It queues `InterpretEmail` (the email id, `knowledge` queue), which starts a `read` run. `EmailInterpreter` then:

1. **Classifies** with `EmailClassifier` on the light model (step `mail_classify`): `question`,
   `information` or `other`, whether it asks and whether it tells something (a mail can do both), a one-line summary,
   the language, and the standalone question or the atomic statements. The subject, the mail's new text and the thread
   before it as context are sent, with addresses masked.
2. **Asks** → copied: nothing is searched. Addressed: an `answer` run (`AnswerQuestion`): hybrid search; `QuestionAnswerer` (step
   `mail_answer`) answers only from the sources it gets, citing them, with a confidence. A partial answer is
   given as far as the sources go, with what they do not tell (`answer_gaps`) stated in the reply. A reply in
   the thread that fills that gap is read with it as context, and filed. Sure enough → `answered`, sent; less
   sure → `unsure`, kept. No sources or no answer → `not_found`, and the sender is told so.
3. **Tells** → a `learn` run (`LearnStatements`). Per statement: an identical fact (same `content_hash`) is a duplicate; otherwise the most
   similar facts go to `FactConflictChecker` (step `mail_conflicts`) in one call. New statements become
   `proposed` facts with `source_type = email`: embedded, but not searched until reviewed. The classifier
   `flag`s a statement that looks like general advice, an opinion, or no answer to the question.
   Contradicting statements are **held** (only as a `statements` row); addressed, the sender
   gets a reply that sets each against the fact it contradicts and that fact's source.
4. **Other** → `no_action`.

**Attachments** are documents. Before the classifier runs, `MailAttachments` sets aside what cannot be read
without downloading it (unknown format, over the limit, an image under `attachments.min_image_bytes`, a
forwarded `.eml`), downloads the rest and hashes it. A file the knowledge base has is mapped to this mail as one
more source — the thread is linked to the existing document, nothing is processed again. The new ones are
listed in the prompt; the classifier decides per attachment (`knowledge` / `ignore`, with a reason), and
knowledge goes through `DocumentIntake` and waits for approval like an upload, its facts proposed like a
mail's, in a `learn` run of its own under the mail's. The decision is kept in `email_attachments`; an admin can add a left-out or
turned-down attachment by hand (`emails.attachments.store`). The document waits in the approvals. The
classifier never makes a statement that only announces or describes an attachment ("the new handbook is
attached"): a mail whose point is to send a file has no statements, its attachments carry the content.

**History.** Quoted or forwarded messages Howy has not read are a source: up to `mail.history_inline_chars`
they are given with the mail (`<forwarded>` / `<history>`, sender name and date only) and statements from them
are marked `from_history`; longer — or a mail longer than `mail.document_min_chars` — they are filed by
`ThreadDocumentWriter` as a `correspondence` document (one section per message, oldest first) that goes
through the pipeline and review like any other.

**Review.** Nothing from mail reaches the knowledge base by itself: every new or conflicting statement waits
(a `confirm_statements` step) until an administrator of the account approves it with the rest of what the mail
brought, on the check page (`ContributionReview`, `StatementReview`); the thread page only shows that it waits. Approving a new statement makes its fact `supplementary`; approving a conflict adds it and expires the
fact it contradicts (`superseded_by_id`); rejecting removes the proposed fact.

The run records where it stands and what came of it (`RunOutcome`: `answered`, `not_found`, `unsure`, `added`,
`duplicate`, `conflict`, and once decided `published` or `rejected`; `no_action`; `suggested` only on mail read before
copied mail stopped answering). The inbox shows that per thread; the thread page shows how the mail was read, why that
led to what followed, and every run.

**Replies** are designed HTML (`resources/views/mail/cc/`, composed by `ReplyComposer`) with the same message as
plain text, which is also what the thread page shows. The Howy wordmark is embedded as an inline image
(`resources/images/mail/howy-logo@3x.png`, Plus Jakarta Sans 800 rendered at 3×, shown at 83×27), since mail clients load no web
fonts; re-render it (ImageMagick with Plus Jakarta Sans 800 and the lime dot) if the wordmark changes. They go out in the Gmail thread (`GmailClient::sendMessage`, `In-Reply-To`/`References`,
`Auto-Submitted: auto-replied`) from the mailbox, in the mail's language when we ship it, and only to senders
the mailbox's rules let Howy answer (see "Sender rules" below).

### Sender rules

Set on the mailbox's card under _Settings → Mailboxes_ (click the card): one access for colleagues, and a list of
exceptions; past three per access the card shows +N, which opens a side panel with all of them (search, filter,
change several at once). Per sender, a `SenderAccess` says what Howy may do with their mail:

| Access         | Learns | Answers | Meaning                                      |
| -------------- | ------ | ------- | -------------------------------------------- |
| `learn_answer` | ✓      | ✓       | everything below                             |
| `learn`        | ✓      | –       | files their mail, never writes to them       |
| `answer`       | –      | ✓       | answers their questions, files nothing       |
| `ignore`       | –      | –       | stores their mail as `skipped`, nothing more |

**Learning** is everything that adds to the knowledge base: proposing statements (`LearnFromMail`), taking
attachments, filing long history as a correspondence document, and fingerprinting what was read. Not learned,
a mail leaves no fingerprints, so the same text forwarded later by a sender Howy learns from is still new.
**Answering** is everything that writes: answering a question, the not-found reply, a conflict reply, and
being copied in on a reply. `Mailbox::maySendTo()` is `answers()`, checked again when a reply is sent. There
is no switch for replies apart from that: a mailbox that should answer no one has no sender on an access that
answers. A sender Howy may only answer gets nothing done when the mailbox is only copied, so that mail is
left alone at once, without a model call. The reading's `decisions` say why a question went unanswered or
information was not learned.

Rules live in `mailbox_rules` (`MailboxRule`), each for one **colleague** (`colleague_id`) or one **domain**
(`domain`, without its `@`, lowercased), never both (a check constraint). `Mailbox::access()` takes the first of
these that matches (mirrored in `resources/js/lib/mailbox-rules.ts`):

1. the rule of the colleague with the sender's address;
2. the rule for the sender's domain (exactly; subdomains do not match). The mailbox's own domain is a domain rule
   like any other, shown on the card as "Colleagues" (default `learn_answer`).

Anyone else is ignored; to read someone else, list them.

A colleague's rule beats their domain's, so one address inside an organisation can be ignored while the rest is
read (`klant.nl` → `learn_answer`, `noreply@klant.nl` → `ignore`). Listing an address makes that person a
`Colleague` (one per address per account, see "Colleagues" in [`adoption-mails.md`](adoption-mails.md)) with a
rule of their own; removing the rule keeps the colleague, whose domain's rule then decides. At most 500 per save.
`MailboxRuleEditor` writes rules, and every change is aimed: the settings form sends the rules it sets and the
ones it removes (`removed_rules`), never "the whole list", so a rule added elsewhere since the page loaded (by
another admin, or on the colleagues page) survives a save. A rule that stays keeps its row.

A domain rule says whether the people it lets in become colleagues (`creates_colleagues`): always for the own
domain, off by default for any other (switch it on for a subsidiary). On a public domain (`config/mailboxes.php`:
gmail.com, outlook.com, …) the own domain would be everyone, so there is no rule for it and such a domain is never
a rule of its own: its addresses are listed one by one. A mailbox connected on one starts with only whoever
connected it, as a colleague with a rule of their own; with no rules it reads no one.

Older mail comes in only through the import dialog (its card's ⋯ menu), where you choose which emails; imported
mail is kept, never interpreted. A mailbox that never imported anything offers this once, on its card: Import…
opens the dialog, and the import ends the offer; No need sets `import_offer_answered_at`
(`MailboxController::dismissImportOffer`).

Replies go through `HowyMailer`, which logs every mail Howy sends (see "Sending and the mail log" in
[`adoption-mails.md`](adoption-mails.md)). A blocked or failed reply is kept there with its text;
one that waits for its mailbox to be reconnected goes once it is. `ReplyStatus::of()` tells where a reply is from its
entry. A reply that went out, or waits, is never sent again, also not when the mail is read again.

`php artisan mail:interpret {account} {email}` interprets a mail on demand (again, or one that was never
queued, such as an import); `--queue` queues it instead.

## Folders

`TopicOrganizer` proposes the first tree (5–8 domains, max three levels) once an account has processed
documents, then files sections into it; a proposed folder too similar to an existing one
(`topics.dedupe_similarity`, embedding cosine) is reused, and a folder past `topics.split_threshold` direct
links is split. AI-made folders are `review_status = new` until approved. Anything with `origin = manual`
(created, renamed, moved or linked by an admin) is never changed by AI. Overviews are rewritten bottom-up for
`summary_stale` folders by `RefreshTopicSummaries`, `KNOWLEDGE_SUMMARY_DELAY` (180) seconds after the first change
and once per account in that time: each overview is a call that reads its whole folder, and the profile follows it,
so a correction and then its document processed again are written up together. A folder whose material did not
change is skipped (`summary_input_hash`). The overviews of clients and projects (`RefreshEntitySummaries`) wait as long.

## Running it

**Files of strangers.** What comes in is never run and never served by address. A file is kept only in a format the
knowledge base reads and only when its content is that format (`DocumentFormat::matches()`), under its sha256 and our
own extension, outside the web root. The tools that read it run without a shell, without our environment
(`ExternalTool`), pandoc with `--sandbox` (an iframe in a HTML file makes it fetch addresses otherwise), and an office
file that unpacks too far is turned away. A mail's attachment is fetched from Gmail when someone asks for it
(`EmailAttachmentController`): PDF and images open, anything else is a download as `application/octet-stream`, nothing
is cached, and names are cleaned (`FileName`).

**Local (macOS):** `brew install postgresql@18 pgvector poppler pandoc qpdf redis`, create the `cc` and
`howy_testing` databases, set `QUEUE_CONNECTION=redis` and the `KNOWLEDGE_*` binary paths if your PHP processes
do not see `/opt/homebrew/bin`. `composer dev` starts Horizon, which works the `default`, `mail` and `knowledge` queues, and `schedule:work`, which runs the scheduler every minute.

**Server (Ubuntu, Forge-like):** the full runbook is `docs/deployment.md`; in short:

```bash
# PostgreSQL 18 + pgvector from the PGDG repository
sudo apt install postgresql-18 postgresql-18-pgvector poppler-utils pandoc qpdf redis-server
# once, as the postgres superuser (the app's database user usually is not one)
sudo -u postgres psql -d cc -c 'CREATE EXTENSION IF NOT EXISTS vector; CREATE EXTENSION IF NOT EXISTS ltree;'
```

- Run Horizon as a daemon (`php artisan horizon`) and the scheduler (`schedule:run` every minute), which runs
  `knowledge:poll-batches` every five minutes (only documents sent to the Batch API wait for it).
- `retry_after` on the queue connections is 960s, above the knowledge jobs' 900s timeout; keep it that way or a
  long job is picked up twice.
- Store originals on an EU S3-compatible bucket with `KNOWLEDGE_DISK=s3` (configure the `s3` disk).

## Seed data

`php artisan knowledge:export-seed` snapshots every account's processed knowledge base — originals, extracted
text, sections, chunks with context lines and embeddings (packed float32), summaries, facts, folders, links,
runs with their steps and usage, clients and projects with what is linked to them — into `database/seeders/data/knowledge/{account}.json.gz` plus `files/`.
`KnowledgeSeeder` (called from `DatabaseSeeder`) restores each snapshot into the account with the same name,
with new ids and every reference remapped, so `php artisan migrate:fresh --seed` gives back a ready knowledge
base in seconds without a single AI call. An account that already has documents is skipped.

Snapshots from before runs (format 1) still import. Export again after changing documents; a snapshot is tied to the embedding model and dimensions it was made with.
The directory is gitignored: snapshots contain the documents themselves and stay on the machine that made them.

## Measuring

- `php artisan knowledge:eval {account} --set=database/eval/kennisbank.json --label=…` — hit@k, MRR, recall,
  fact rate, tokens and latency per category; reports land in `storage/app/private/eval/`. The bundled set
  covers the example handbook in `tests/Fixtures/Knowledge`; extend it with real documents per tenant.
- `php artisan knowledge:replay <step> [--agent=] [--limit=20] [--model=] [--provider=] [--effort=] [--noise]` —
  runs the calls that were kept again under other settings and holds the answers against the kept ones: choices
  and numbers equal or not, written text by likeness, listed items (facts, statements) by how many are found
  again, with tokens and time before and after. `--noise` also reruns them unchanged: two answers to one prompt
  never agree fully, and that is the yardstick. It calls the provider for real, changes nothing in the knowledge
  base, and its calls are recorded as `replay:<step>`. Use it before moving a step to another model or provider,
  lowering its effort, or after rewriting a prompt.
- `php artisan knowledge:usage --since=2026-10-01` — tokens and estimated cost per account, step and model.
  `/admin/ai` shows the same with filters, per thread and message, and every call with its payload.

## Tests

The suite never calls a provider: `phpunit.xml` forces an empty `OPENAI_API_KEY`, `Tests\Concerns\FakesKnowledgeAi`
fakes embeddings (deterministic bag-of-words vectors) and every agent, `Process::fake()` stands in for the CLI
tools (fixtures: `tests/Fixtures/Knowledge/*.pdf.xml`, `*.docx.json`, `*.pptx.json`, `*.xlsx.json`, `*.csv.json`),
Gmail attachments and the Batch API are faked over HTTP, and `Tests\Concerns\ApprovesDocuments` approves what
a test needs searchable. Calls go one at a time through the faked agents (`KNOWLEDGE_LLM_CONCURRENCY=1` in
`phpunit.xml`); sending several together is tested over `Http::fake()` in `AiGatewayManyTest`.
Isolation is covered per screen and for search.
