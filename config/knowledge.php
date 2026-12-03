<?php

/*
 * The knowledge base: uploaded documents are extracted, chunked, embedded and
 * enriched into a searchable, source-traceable store. See docs/plan-kennisbank.md.
 */

return [

    /*
    | Where originals and their extracted JSON live. Private: files are only ever
    | served through a controller with a tenant-scoped binding.
    */
    'disk' => env('KNOWLEDGE_DISK', 'knowledge'),

    /*
    | Processing runs on its own queue so a large document never holds up mail,
    | and reading, answering and learning from a mail on another, so a mail
    | never waits behind a document.
    */
    'queue' => env('KNOWLEDGE_QUEUE', 'knowledge'),
    'mail_queue' => env('KNOWLEDGE_MAIL_QUEUE', 'mail'),

    'upload' => [
        'max_kilobytes' => (int) env('KNOWLEDGE_MAX_UPLOAD_KB', 51200),
        'max_pages' => (int) env('KNOWLEDGE_MAX_PAGES', 500),
        // The formats accepted are those of App\Enums\DocumentFormat.
    ],

    /*
    | CLI tools used for extraction. Configurable because a web or queue process
    | often runs with a narrower PATH than a login shell (e.g. /opt/homebrew/bin).
    */
    'binaries' => [
        'pdftohtml' => env('KNOWLEDGE_PDFTOHTML', 'pdftohtml'),
        'pdfinfo' => env('KNOWLEDGE_PDFINFO', 'pdfinfo'),
        'pdftoppm' => env('KNOWLEDGE_PDFTOPPM', 'pdftoppm'),
        'tesseract' => env('KNOWLEDGE_TESSERACT', 'tesseract'),
        'qpdf' => env('KNOWLEDGE_QPDF', 'qpdf'),
        'pandoc' => env('KNOWLEDGE_PANDOC', 'pandoc'),
    ],

    'extraction' => [
        // Fewer characters than this on a page with content means "probably scanned".
        'scanned_page_min_chars' => 50,
        // Pages sent to the LLM fallback per request.
        'fallback_pages_per_request' => 20,
        // "tesseract" reads scanned pages on our own machine first (pdftoppm
        // and tesseract must be installed, with the languages below); only a
        // page that does not come out as running text goes to the LLM.
        'ocr' => env('KNOWLEDGE_OCR'),
        'ocr_languages' => env('KNOWLEDGE_OCR_LANGUAGES', 'nld+eng'),
        'ocr_min_chars' => 200,
        'ocr_min_word_share' => 0.7,
        'timeout_seconds' => 300,
        // What an office file (a zip) may unpack to.
        'max_unpacked_megabytes' => 300,
    ],

    'chunking' => [
        'min_tokens' => 150,
        'target_tokens' => 500,
        'max_tokens' => 800,
        'overlap_tokens' => 50,
        // Context lines per chunk ("contextual retrieval"): "llm" asks a model
        // for them, "off" leaves them out (the title and heading path are in
        // the search index either way). Compare with `php artisan
        // knowledge:eval` before turning them off.
        'context_lines' => env('KNOWLEDGE_CONTEXT_LINES', 'llm'),
        // Chunks per context-line request; the whole document is the cached prefix.
        'context_group_size' => 16,
        // Above this, the context prompt uses the summary and neighbouring sections.
        'full_document_max_tokens' => 150000,
    ],

    'embeddings' => [
        'provider' => env('KNOWLEDGE_EMBEDDING_PROVIDER', 'openai'),
        'model' => env('KNOWLEDGE_EMBEDDING_MODEL', 'text-embedding-3-large'),
        // Changing this needs a migration and `php artisan knowledge:reembed`.
        'dimensions' => 1024,
    ],

    /*
    | The model per step. Each step can move to another model or provider on its
    | own once the evaluation says so (php artisan knowledge:replay).
    */
    'llm' => [
        'provider' => env('KNOWLEDGE_LLM_PROVIDER', 'openai'),
        // A step with a provider of its own, e.g. KNOWLEDGE_PROVIDER_CONTEXT=ollama
        // with KNOWLEDGE_MODEL_CONTEXT set to a model that provider serves. See
        // "Another provider for a step" in docs/knowledge-base.md.
        'providers' => array_filter([
            'extraction_fallback' => env('KNOWLEDGE_PROVIDER_EXTRACTION'),
            'image_read' => env('KNOWLEDGE_PROVIDER_IMAGE_READ'),
            'context' => env('KNOWLEDGE_PROVIDER_CONTEXT'),
            'summary' => env('KNOWLEDGE_PROVIDER_SUMMARY'),
            'topics' => env('KNOWLEDGE_PROVIDER_TOPICS'),
            'topic_summary' => env('KNOWLEDGE_PROVIDER_TOPIC_SUMMARY'),
            'mail_classify' => env('KNOWLEDGE_PROVIDER_MAIL_CLASSIFY'),
            'mail_answer' => env('KNOWLEDGE_PROVIDER_MAIL_ANSWER'),
            'mail_conflicts' => env('KNOWLEDGE_PROVIDER_MAIL_CONFLICTS'),
            'fact_conflicts' => env('KNOWLEDGE_PROVIDER_FACT_CONFLICTS'),
            'knowledge_profile' => env('KNOWLEDGE_PROVIDER_PROFILE'),
            'document_fit' => env('KNOWLEDGE_PROVIDER_DOCUMENT_FIT'),
            'entity_link' => env('KNOWLEDGE_PROVIDER_ENTITY_LINK'),
            'entity_backfill' => env('KNOWLEDGE_PROVIDER_ENTITY_BACKFILL'),
            'entity_summary' => env('KNOWLEDGE_PROVIDER_ENTITY_SUMMARY'),
            'translate' => env('KNOWLEDGE_PROVIDER_TRANSLATE'),
        ]),
        // Providers on our own machines: no key to wait for.
        'keyless_providers' => ['ollama'],
        'models' => [
            'extraction_fallback' => env('KNOWLEDGE_MODEL_EXTRACTION', 'gpt-6-luna'),
            // Images shared as documents: what they show and the text on them.
            'image_read' => env('KNOWLEDGE_MODEL_IMAGE_READ', 'gpt-6-luna'),
            'context' => env('KNOWLEDGE_MODEL_CONTEXT', 'gpt-6-luna'),
            'summary' => env('KNOWLEDGE_MODEL_SUMMARY', 'gpt-6-luna'),
            'facts' => env('KNOWLEDGE_MODEL_FACTS', 'gpt-6-luna'),
            'topics' => env('KNOWLEDGE_MODEL_TOPICS', 'gpt-6-luna'),
            'topic_summary' => env('KNOWLEDGE_MODEL_TOPIC_SUMMARY', 'gpt-6-luna'),
            // Mail to a mailbox: a light model sorts it, the others act on it.
            'mail_classify' => env('KNOWLEDGE_MODEL_MAIL_CLASSIFY', 'gpt-6-luna'),
            'mail_answer' => env('KNOWLEDGE_MODEL_MAIL_ANSWER', 'gpt-6-luna'),
            'mail_conflicts' => env('KNOWLEDGE_MODEL_MAIL_CONFLICTS', 'gpt-6-luna'),
            // A new document's facts held against the facts already known.
            'fact_conflicts' => env('KNOWLEDGE_MODEL_FACT_CONFLICTS', 'gpt-6-luna'),
            // What the knowledge base is about, and whether a document belongs in it.
            'knowledge_profile' => env('KNOWLEDGE_MODEL_PROFILE', 'gpt-6-luna'),
            'document_fit' => env('KNOWLEDGE_MODEL_DOCUMENT_FIT', 'gpt-6-luna'),
            // What a document and its facts are about.
            'entity_link' => env('KNOWLEDGE_MODEL_ENTITY_LINK', 'gpt-6-luna'),
            'entity_backfill' => env('KNOWLEDGE_MODEL_ENTITY_BACKFILL', 'gpt-6-luna'),
            'entity_summary' => env('KNOWLEDGE_MODEL_ENTITY_SUMMARY', 'gpt-6-luna'),
            // What was written in another language, into the knowledge base's.
            'translate' => env('KNOWLEDGE_MODEL_TRANSLATE', 'gpt-6-luna'),
        ],
        // Calls of one step that do not need each other's answer (a summary per
        // section, a context line per group of chunks) go out this many at a
        // time. 1 sends them one after another.
        'concurrency' => (int) env('KNOWLEDGE_LLM_CONCURRENCY', 8),
        // How long one call may take before it is given up and asked once more.
        // The slowest that ever answered took 20 seconds; a connection that
        // hangs should not hold a document for five minutes.
        'timeout_seconds' => (int) env('KNOWLEDGE_LLM_TIMEOUT', 90),
        // How much thinking an agent gets where the provider lets us say: low for
        // the ones that only rewrite what they are given. One left out thinks as
        // much as the provider sees fit. Change one only after
        // `php artisan knowledge:replay` shows what it does to the outcome.
        'effort' => [
            'ContextLineWriter' => env('KNOWLEDGE_EFFORT_CONTEXT', 'low'),
            'SectionEnricher' => env('KNOWLEDGE_EFFORT_SECTIONS', 'low'),
            'SectionGroupEnricher' => env('KNOWLEDGE_EFFORT_SECTIONS', 'low'),
            'EmailClassifier' => env('KNOWLEDGE_EFFORT_MAIL_CLASSIFY', 'low'),
            'DocumentSummarizer' => env('KNOWLEDGE_EFFORT_DOCUMENT_SUMMARY', 'low'),
            'TopicSummarizer' => env('KNOWLEDGE_EFFORT_TOPIC_SUMMARY', 'low'),
            'EntitySummarizer' => env('KNOWLEDGE_EFFORT_ENTITY_SUMMARY', 'low'),
            'KnowledgeTranslator' => env('KNOWLEDGE_EFFORT_TRANSLATE', 'low'),
            'TopicAssigner' => env('KNOWLEDGE_EFFORT_TOPICS'),
            'FactConflictChecker' => env('KNOWLEDGE_EFFORT_CONFLICTS'),
            'EntityLinker' => env('KNOWLEDGE_EFFORT_ENTITY_LINK'),
            'DocumentFitJudge' => env('KNOWLEDGE_EFFORT_DOCUMENT_FIT'),
            'QuestionAnswerer' => env('KNOWLEDGE_EFFORT_MAIL_ANSWER'),
        ],
        // Prompt caching (see PromptCache): these models write a cache only
        // where a request says so, instead of at the end of every request.
        'prompt_cache' => [
            'explicit' => (bool) env('KNOWLEDGE_PROMPT_CACHE_EXPLICIT', true),
            'models' => '/^gpt-(5\\.[6-9]|[6-9])/',
        ],
    ],

    /*
    | Summaries and facts per section: "sync" asks for them right away, several
    | at a time; "batch" sends them to the provider's batch API (half price,
    | results within 24 hours, collected by knowledge:poll-batches). A document
    | costs a few cents either way, so batch is for bulk only: with batch_from
    | set, a version with at least that many sections to ask about goes to the
    | batch API even in sync mode.
    */
    'enrichment' => [
        'mode' => env('KNOWLEDGE_ENRICHMENT_MODE', 'sync'),
        'batch_from' => (int) env('KNOWLEDGE_ENRICHMENT_BATCH_FROM', 0),
        // A section of at most this many tokens, in the language summaries are
        // written in, is its own summary: nothing is asked for it, or facts
        // only. 0 asks for a summary of every section.
        'verbatim_max_tokens' => (int) env('KNOWLEDGE_ENRICHMENT_VERBATIM_TOKENS', 80),
    ],

    'search' => [
        'candidate_limit' => 40,
        'max_tokens' => 4000,
        // Reciprocal rank fusion constant.
        'rrf_k' => 60,
        // Vector hits below this cosine similarity are noise, not answers.
        'min_similarity' => 0.35,
        // A hit that only the vector search found must clear a higher bar:
        // with context lines embedded, any question in the documents' domain
        // scores ~0.38 against them, while real answers score ~0.47 and up.
        'min_similarity_vector_only' => 0.45,
        'query_embedding_cache_hours' => 24,
    ],

    /*
    | Mail addressed to a mailbox is answered or filed. See docs/knowledge-base.md.
    */
    'mail' => [
        // Tokens of knowledge given to the model that answers a question.
        'answer_max_tokens' => 3000,
        // Existing facts a new statement is compared with.
        'conflict_candidates' => 5,
        // A question written to the mailbox is answered only when the
        // answering model is at least this sure; below it the answer is kept.
        'answer_min_confidence' => (float) env('KNOWLEDGE_MAIL_ANSWER_MIN_CONFIDENCE', 0.75),
        // Characters of the message a reply answers, given as context.
        'context_max_chars' => 3000,
        // Characters of the rest of the thread, with what Howy did with it.
        'thread_max_chars' => 6000,
        // How long a mail waits for earlier mails of its thread to be read.
        'thread_wait_minutes' => 15,
        // Read once: a paragraph needs this many letters and digits to be
        // recognised again (shorter ones are greetings and sign-offs), and a
        // quoted message counts as read when this share of it was.
        'min_paragraph_chars' => 40,
        'quote_known_ratio' => 0.8,
        // History not read before is read with the mail up to this many
        // characters; longer, or a mail longer than document_min_chars, is
        // filed as a correspondence document of its own.
        'history_inline_chars' => 8000,
        'document_min_chars' => 12000,
    ],

    'attachments' => [
        // Attachments of mail to a mailbox are read like uploads.
        'enabled' => (bool) env('KNOWLEDGE_MAIL_ATTACHMENTS', true),
        // Gmail's own limit is 25 MB.
        'max_kilobytes' => (int) env('KNOWLEDGE_MAIL_ATTACHMENT_MAX_KB', 25600),
        // Smaller images are logos, icons and signature banners.
        'min_image_bytes' => 15360,
    ],

    'placement' => [
        // A file sharing this share of its sections with a live document is
        // taken to be a new version of it.
        'min_section_overlap' => 0.3,
    ],

    'review' => [
        // New facts of a version held against what is known (a ceiling against
        // runaway cost, not a sample: every fact of a real document fits), and
        // how many go to the conflict check per request.
        'max_facts' => 20000,
        'conflict_group_size' => 20,
        'conflict_candidates' => 5,
        'min_similarity' => 0.5,
    ],

    'fit' => [
        // What the knowledge base is about, as long as it may get (a person
        // writing it included), and the approved material it is written from.
        'profile_max_chars' => 3000,
        'material_max_chars' => 24000,
        // Section summaries of a document held against it.
        'outline_max_chars' => 60000,
    ],

    'translation' => [
        // Entries put into the knowledge base's language per request.
        'group_size' => 25,
    ],

    /*
    | Clients, projects and whatever else knowledge can be about.
    */
    'entities' => [
        'min_alias_chars' => 2,
        // Left off a name when names are compared.
        'legal_suffixes' => ['bv', 'b v', 'nv', 'n v', 'vof', 'v o f', 'cv', 'gmbh', 'ag', 'ltd', 'limited', 'llc', 'inc', 'plc', 'sa', 'sarl', 'bvba', 'holding'],
        // Suggested while searching for one to link to.
        'lookup_limit' => 20,
        // What the model is told of: the likeliest of each kind, with a few facts.
        'candidates_per_type' => 15,
        'candidate_facts' => 3,
        'candidate_min_similarity' => 0.4,
        'ngram_max_words' => 4,
        // A proposed one whose name is this like an existing one is that one, as a guess.
        'similar_entity' => 0.85,
        // The overview of one: how many facts, and how long to wait for more
        // changes, so that what happens shortly after one another (a correction,
        // then the document processed again) is written up once.
        'summary_max_facts' => 60,
        'summary_delay_seconds' => (int) env('KNOWLEDGE_SUMMARY_DELAY', 180),
        // Finding what is known already: names per call, from where a match is
        // linked, and from where someone is asked.
        'backfill_group_size' => 40,
        'backfill_min_confidence' => 0.7,
        'backfill_ask_confidence' => 0.3,
        // What a source mail tells of what its document is.
        'mail_context_chars' => 2000,
    ],

    'topics' => [
        'max_depth' => 3,
        'max_per_section' => 3,
        // A proposed topic this similar to an existing one is linked, not created.
        'dedupe_similarity' => 0.88,
        // A topic with more direct links than this gets a split proposal.
        'split_threshold' => 25,
        // How long the overviews wait for more changes before they are rewritten:
        // each is a call that reads the whole folder, and the profile follows.
        'summary_delay_seconds' => (int) env('KNOWLEDGE_SUMMARY_DELAY', 180),
    ],

    /*
    | USD per million tokens, for the usage estimates. Batch requests are billed
    | at half. Update when the provider's prices change.
    */
    'pricing' => [
        // cache_write: what a token written to the prompt cache costs; 1.25
        // times the input price where it is left out.
        'gpt-6-luna' => ['input' => 0.10, 'cached_input' => 0.01, 'output' => 0.50],
        'gpt-5.4-mini' => ['input' => 0.75, 'cached_input' => 0.075, 'output' => 4.50],
        'text-embedding-3-large' => ['input' => 0.13, 'cached_input' => 0.13, 'output' => 0.0],
    ],

    /*
    |--------------------------------------------------------------------------
    | AI call log
    |--------------------------------------------------------------------------
    |
    | Every call's tokens, cost, latency and outcome are kept for good. What was
    | sent and received (customer text) is kept encrypted for a while so an
    | admin can see how the app uses AI, then pruned by knowledge:prune-ai-payloads.
    */
    'ai_log' => [
        'payloads' => (bool) env('AI_LOG_PAYLOADS', true),
        'payload_retention_days' => (int) env('AI_LOG_PAYLOAD_RETENTION_DAYS', 30),
    ],

];
