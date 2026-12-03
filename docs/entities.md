# Clients, projects and other kinds

Knowledge can be about a client, a project or any other kind of thing an account defines. In code that is an
**entity**; in the app the word is never used, people see the names of their own kinds.

Howy recognises them in mail and documents and fills in what it thinks on the check page; people curate and link by
hand too. What a link means for search, conflicts and answers is below.

## Data

Every table has `account_id` and its model uses `BelongsToAccount`.

| Table                                       | Holds                                                                                                                                                             |
| ------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `entity_types`                              | the kinds: name, what it is, how to spot it, whether it is recognised (`is_enabled`) and whether the AI may propose new ones (`ai_may_propose`)                   |
| `entities`                                  | name, `normalized_name`, description, `status` (active, archived), `origin`; `summary` and `embedding` are for later steps                                        |
| `entity_identifiers`                        | what it is recognised by: `name`, `alias`, `email_domain`, `email_address`, `code`. The `name` row follows the entity's own name                                  |
| `entity_external_refs`                      | `provider` + `external_id` (+ `url`) in another system, such as a CRM. Read-only in the app; nothing is synced yet                                                |
| `entity_relation_types`, `entity_relations` | how kinds relate, named from both sides (`inverse_name` null: the same both ways), and whether the relation shares knowledge                                      |
| `entity_links`                              | what is about an entity: exactly one of a statement, fact, document version, email or folder, by a real foreign key (check constraint on it)                      |
| `entity_mentions`, `entity_mention_targets` | a name in a mail or document, what Howy makes of it, what a person said, and which waiting statement, fact or version is about it; later the memory of the answer |
| `accounts.entity_awareness`                 | on or off                                                                                                                                                         |

- **What has no link is about the whole organisation.**
- **Never `attach()` on a pivot:** it skips `BelongsToAccount`, so there is no `account_id`. Always
  `EntityLink::create()`, through `EntityLinks`.
- **A thread is one thing.** A link is on each mail; a thread shows those of all its mails, and taking one away takes it
  away from all of them.
- **A document's links are on its version.** When a new version is approved, `EntityLinks::carryOver()` takes over what
  people and identifiers said of the one before, not what the AI said. An entity's page goes by the published version.

## What a link changes

`EntityScope` says what two claims have to do with each other, in one place:

| A claim          | and a known fact                | can be                                               |
| ---------------- | ------------------------------- | ---------------------------------------------------- |
| without entities | without entities                | the same, or a contradiction                         |
| about an entity  | about the same one (shares one) | the same, or a contradiction                         |
| about an entity  | without entities                | an **exception**: both hold, the rule stays as it is |
| about an entity  | about another                   | nothing to do with each other                        |
| without entities | about an entity                 | nothing to do with each other                        |

- **Compared with:** `LearnStatements` and `FactReconciler` look for candidates about the same first, then rules of the
  whole organisation. `FactReconciler::within()` holds the model to the table. `FactConflictChecker(entities: true)`
  knows about `about`, `scope="company"` and the verdict `exception`; when nothing is about an entity, prompt and schema
  are as they were.
- **An exception is something that is added** (`StatementVerdict::adds()`): use that instead of comparing with `New`.
  Nothing expires because of it. The check page shows it under _what is added_, next to its rule.
- **What counts is what the two are about when it is decided**, not when it was judged: linking a waiting fact turns a
  conflict with a rule into an exception, taking the link away turns it back into a conflict, without a suggestion.
  `ContributionClaims` shows it so, `DocumentReview` and `StatementReview` act on it.
- **Statements hold the links while a claim waits**; `FactWriter` gives them to its fact. A duplicate takes its links
  along to the fact that stays (`FactSources`).
- **Search** (`SearchQuery::$entityIds`): null looks at everything, none at the whole organisation only, ids at those and
  the whole organisation. A fact goes by its own links, a passage by those of its document version. Linking a document
  does not link its facts.
- **Answers** (`answers.entity_ids`, null: not about anything in particular): `AnswerQuestion` adds what is one sharing
  relation away (`EntityRelations::sharing()`, either side, no further) and labels each source. `QuestionAnswerer` puts an
  entity's own fact before the rule, and asked in general says what goes for whom.
- **The profile** is written from what is about the whole organisation, and names the kinds it keeps track of.

## Recognition

Nothing exists and nothing is linked before it is approved. Until then a waiting claim is about a **mention**:
`entity_mentions.answer` and `entity_id` are what counts now (the person's `resolution`, else Howy's `suggestion`), and
`EntityScope` counts them in; a mention that is new or that nobody could place is told apart as a negative id. Live
facts never wait for a mention.

1. **Candidates** (`EntityCandidates`): domain, address and code (compared here, never sent), the thread, names and other
   names (n-grams; up to three letters only as written in capitals), abbreviations, what is known (the linked facts most
   like the text) and spelling (embedding, `EmbedEntities`). At most `candidates_per_type` of each kind.
2. **The model** gets the kinds, the candidates with a few facts, and earlier answers (`EntityPrompt`): mail in
   `EmailClassifier(entities: true)`, a document in `EntityLinker` (step `entity_link`, with what was written along
   as the best evidence of a tie). Switched off, prompt and schema are as they always were. A document is one request,
   without its facts: it says whose document it is and names only the sections that are about someone else (or about
   ourselves). A fact is about what its section is about, else what the document is about
   (`DocumentEntities::recognise`); what it is really about instead is a person's to say (`KnowledgeCorrections`). A
   published version processed again with nothing changed that the answer depends on (text, facts, mails, who is
   known: `input_hash` on the step) is not asked about again.
3. **`MentionReading`** holds the answer to what is known: only ids it was offered, no new one of a closed kind or by a
   known name, and certain only where something says who it is. An abbreviation is always a guess. A role or a blank in
   a document (Controller, opdrachtgever, "[name of customer]") is no name: the model marks it (`role`), it is called after
   who has it when the document says so, and else what is said of it is about whoever the document is about
   (`DocumentEntities::withoutRoles`). Only in a document that names nobody is it asked, and the answer is not remembered.
4. **The check page** asks each name once for the whole contribution (`ContributionQuestions`, `QuestionCard`): certain,
   a guess, new, another organisation (what is it to us?), or without a suggestion, and then someone has to choose. An
   organisation that does not belong has what is about it left out. `knowledge.contributions.answer`.
5. **`EntityQuestions`**: an answer counts at once, goes for the rest of the thread and judges again what depends on it
   (`JudgeClaims`; it cannot be approved meanwhile). Approving creates what is new, makes the links and remembers the
   answer; the name itself only when that was asked.

A published document that is processed again gets only what is certain. Reading a mail again looks again at its waiting
documents (`RecogniseInDocument`), without processing them. `DocumentFit` is told what a document is about that we have
to do with: that is a tie, so it belongs.

**Overviews** (`EntitySummaryWriter`, step `entity_summary`) are written from live facts, documents and relations, and
rewritten when one of them changes (`EntityLinks::changed()`).

**Finding what is known already** is a run (`RunKind::Link`, `LinkKnowledge`, `ExistingKnowledge`), for one or a whole
kind: identifiers link by themselves, a name goes to `EntityMatchJudge` and is linked from `backfill_min_confidence`,
asked on the run's own check page from `backfill_ask_confidence`. Its links carry `run_id` and can be taken back.

## Saying what it is not about

Taking a client off knowledge never just deletes the link: what is left without one counts for the whole organisation,
so that would make a client's terms company rules without anyone seeing it. The `×` on a chip asks what it is about
then (`EntityLinkController::correct`, `KnowledgeCorrections`):

| Answer                 | On a fact or document                                                               | On a thread |
| ---------------------- | ----------------------------------------------------------------------------------- | ----------- |
| another one            | judged against that one's facts and the rules of the whole organisation, then moved | at once     |
| the whole organisation | judged against the rules of the whole organisation, then moved                      | at once     |
| does not belong here   | ignored at once (see `knowledge-base.md`, "Ignored")                                | not offered |

- **Judged only when it goes somewhere it was not**: the whole organisation (its last link goes) or another one. Taking
  off one of several links, adding one, a thread and anything that still waits apply at once. A folder's link is for
  finding one's way only: its `×` simply removes it (`destroy` refuses every other link).
- **A `correct` run** (`JudgeCorrection`) holds each fact that moves against the nearest facts that count where it goes
  (`FactReconciler::nearestIn()` and `check()`, cost on the run). Nothing contradicts it: it moves, in one transaction
  with the document's links and its facts. Something does: step `confirm_correction` waits, and the run's check page
  (`knowledge/approvals/{run}`, `CorrectionPresenter`) shows each conflict with Howy's suggestion: it holds and the
  known one expires, it stays where it was, or it is ignored. One button decides, on what was seen (a fingerprint), as
  on every check page. Until then it stays where it was. Judging that keeps failing asks about every fact instead of
  letting it through. A new answer about the same thing replaces one that is still open. A duplicate is not a conflict.
- **A document takes its facts about it along** (`with_facts`, asked in the dialog, yes filled in). Without them only
  its passages move.
- **The answer is kept** (`knowledge_corrections`): `EntityLinks::denied()` stops Howy from linking it again by itself, in
  reading a mail (`EmailInterpreter::linkThread`), recognising in a document (`DocumentEntities`) and finding existing
  knowledge (`ExistingKnowledge`). A document's answer goes for each of its versions and, when they went along, its
  facts; a mail's for its thread. A person can always link it again.

## Code

In `App\Services\Knowledge\Entities`:

- `EntityAwareness`: on or off. Switching on asks, as long as there are no kinds, which examples to start with: clients,
  projects, and whether projects belong to clients. Those are made in the knowledge base's language, as rows like any
  other; picking none is fine. Switching off keeps everything.
- `EntityNames`: how names are compared. Without accents, capitals, punctuation or a legal form
  (`knowledge.entities.legal_suffixes`).
- `EntityCatalog`: the one place that makes, renames, archives and merges entities. Merging moves links, identifiers,
  references and relations without doubling any, and the old name becomes an alias.
- `EntityLinks`: says what something is about and reads it back, and whether a person said it is not.
- `KnowledgeCorrections`, `CorrectionPresenter`: what it is about after all, see above.
- `EntityScope`, `EntityRelations`: see above.

`App\Concerns\EntityValidationRules` refuses what says nothing about who it is: a public mail domain, the account's own
domain or a connected mailbox's, an address as a name.

## Screens

Everyone in the account reads, its administrators change.

- _Settings → Clients, projects and other kinds_: on or off, and the kinds, each with what it is connected to (the
  relation types, read from its side). A kind with entities is not removed; an empty one goes with the connections
  nothing uses.
- `knowledge/entities`: the list per kind, and a page for each with its facts, documents, threads, folders, relations and
  what it is recognised by.
- The knowledge search has a filter on what it is about, and a page per entity asks with that filled in; it can also show
  the facts of what shares its knowledge with it.
- Chips on a folder, a document, each of its facts and a thread; adding and correcting only while it is switched on.
  The entity page corrects its facts, documents and threads the same way.

A snapshot (`knowledge:export-seed`) takes entities and their links along, not those of mail.

Tests: `EntityAwarenessSettingsTest`, `EntityCurationTest`, `EntityKnowledgeTest`, `EntityIsolationTest`,
`MailEntityRecognitionTest`, `DocumentEntityLinkingTest`, `EntitySummaryTest`, `ExistingKnowledgeTest`,
`KnowledgeSnapshotTest`.
