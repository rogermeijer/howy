# Clients, projects and other kinds

Knowledge can be about a client, a project or any other kind of thing an account defines. In code that is an
**entity**; in the app the word is never used, people see the names of their own kinds.

What is built: the store, the settings, curation and linking by hand, and what a link means for search, conflicts and
answers. Recognition in mail and documents comes later: until then nothing is linked unless a person does it, and a
question by mail is never asked _about_ something.

## Data

Every table has `account_id` and its model uses `BelongsToAccount`.

| Table                                       | Holds                                                                                                                                           |
| ------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| `entity_types`                              | the kinds: name, what it is, how to spot it, whether it is recognised (`is_enabled`) and whether the AI may propose new ones (`ai_may_propose`) |
| `entities`                                  | name, `normalized_name`, description, `status` (active, archived), `origin`; `summary` and `embedding` are for later steps                      |
| `entity_identifiers`                        | what it is recognised by: `name`, `alias`, `email_domain`, `email_address`, `code`. The `name` row follows the entity's own name                |
| `entity_external_refs`                      | `provider` + `external_id` (+ `url`) in another system, such as a CRM. Read-only in the app; nothing is synced yet                              |
| `entity_relation_types`, `entity_relations` | how kinds relate, named from both sides (`inverse_name` null: the same both ways), and whether the relation shares knowledge                    |
| `entity_links`                              | what is about an entity: exactly one of a statement, fact, document version, email or folder, by a real foreign key (check constraint on it)    |
| `accounts.entity_awareness`                 | on or off                                                                                                                                       |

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

## Code

In `App\Services\Knowledge\Entities`:

- `EntityAwareness`: on or off. Switching on asks, as long as there are no kinds, which examples to start with: clients,
  projects, and whether projects belong to clients. Those are made in the knowledge base's language, as rows like any
  other; picking none is fine. Switching off keeps everything.
- `EntityNames`: how names are compared. Without accents, capitals, punctuation or a legal form
  (`knowledge.entities.legal_suffixes`).
- `EntityCatalog`: the one place that makes, renames, archives and merges entities. Merging moves links, identifiers,
  references and relations without doubling any, and the old name becomes an alias.
- `EntityLinks`: says what something is about and reads it back.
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
- Chips on a folder, a document, each of its facts and a thread; adding and removing only while it is switched on.

A snapshot (`knowledge:export-seed`) takes entities and their links along, not those of mail.

Tests: `EntityAwarenessSettingsTest`, `EntityCurationTest`, `EntityKnowledgeTest`, `EntityIsolationTest`,
`KnowledgeSnapshotTest`.
