<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<int, int> email id => the run that read it */
    private array $readRuns = [];

    /** @var array<int, int> email id => the run that answered it */
    private array $answerRuns = [];

    /** @var array<int, int> email id => the run that learned from it */
    private array $learnRuns = [];

    /** @var array<int, int> document version id => the run that processed it */
    private array $versionRuns = [];

    /**
     * What was done with a mail or a document moves from the mail and the
     * document to runs, and the columns and tables it was kept in go.
     *
     * Every account's rows, as they are: no models, no events, no tenant. Each
     * row keeps the account of the row it came from, and a reference to
     * something gone, or of another account, is dropped. All in the migration's
     * one transaction: should anything not add up, nothing has changed.
     */
    public function up(): void
    {
        $this->mails();
        $this->versions();
        $this->attachments();
        $this->replies();
        $this->usage();
        $this->settle();
        $this->check();
        $this->drop();
    }

    /**
     * What went is gone: put the backup back, with the release before this.
     */
    public function down(): void
    {
        throw new RuntimeException('Not reversible: restore the database backup together with the previous release.');
    }

    private function mails(): void
    {
        DB::table('email_interpretations')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                $email = DB::table('emails')->where('id', $row->email_id)->first();
                $citations = $this->json($row->citations);

                if ($row->status === 'skipped') {
                    $this->skip($email, $this->reason($row, $email), $this->twin($email));
                } elseif ($row->status === 'done' && $row->outcome === 'duplicate' && $row->intent === null) {
                    $this->skip($email, 'nothing_new', array_map(intval(...), array_column(array_filter($citations, fn (array $citation): bool => $citation['type'] === 'email'), 'id')));
                } else {
                    $this->reading($row, $email);
                }
            }
        });

        // Came in and was left alone, from before that was kept.
        DB::table('emails')
            ->where('source', '!=', 'import')
            ->whereNull('skip_reason')
            ->whereNotExists(fn ($query) => $query->from('email_interpretations')->whereColumn('email_interpretations.email_id', 'emails.id'))
            ->update(['skip_reason' => 'not_read']);

        // A rating link holds the id of the interpretation it was about, for
        // good: answers keep those ids, and no new one ever takes one.
        DB::statement("select setval(pg_get_serial_sequence('answers', 'id'), greatest((select max(id) from email_interpretations), (select max(id) from answers), 1))");
    }

    /**
     * @param  list<int>  $references
     */
    private function skip(stdClass $email, string $reason, array $references): void
    {
        DB::table('emails')->where('id', $email->id)->update([
            'skip_reason' => $reason,
            'skip_reference_ids' => $references === [] ? null : json_encode($references),
        ]);
    }

    private function reason(stdClass $row, stdClass $email): string
    {
        return match (true) {
            $row->sender_access === 'ignore' => 'sender_not_allowed',
            $row->mode === 'copied' && $row->sender_access === 'answer' => 'copied_not_learning',
            $this->twin($email) !== [] => 'read_elsewhere',
            default => 'not_read',
        };
    }

    /**
     * The same mail, read through another of the account's mailboxes.
     *
     * @return list<int>
     */
    private function twin(stdClass $email): array
    {
        if ($email->message_id_header === null) {
            return [];
        }

        return array_values(DB::table('emails')
            ->join('email_interpretations', 'email_interpretations.email_id', '=', 'emails.id')
            ->where('emails.account_id', $email->account_id)
            ->where('emails.message_id_header', $email->message_id_header)
            ->where('emails.id', '!=', $email->id)
            ->where('email_interpretations.status', 'done')
            ->limit(1)
            ->pluck('emails.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    private function reading(stdClass $row, stdClass $email): void
    {
        $done = $row->status === 'done';
        $worked = $done ? ($row->processed_at ?? $row->updated_at) : null;

        $run = $this->run($row, [
            'kind' => 'read',
            'trigger' => 'mail',
            'email_id' => $row->email_id,
            'title' => $this->title($email->subject),
            'status' => match ($row->status) {
                'done' => 'done',
                'failed' => 'failed',
                // Was underway: runs:resume reads it again.
                default => 'queued',
            },
            'outcome' => $done ? $row->outcome : null,
            'error' => $row->error,
            'started_at' => $row->created_at,
            'worked_at' => $worked,
            'finished_at' => $row->status === 'failed' ? ($row->processed_at ?? $row->updated_at) : $worked,
        ]);

        $this->readRuns[(int) $row->email_id] = $run;

        if (! $done && $row->answer === null) {
            return;
        }

        DB::table('email_readings')->insert([
            'account_id' => $row->account_id,
            'run_id' => $run,
            'email_id' => $row->email_id,
            'mode' => $row->mode,
            'sender_access' => $row->sender_access,
            'intent' => $row->intent,
            'intent_confidence' => $row->intent_confidence,
            'summary' => $row->summary,
            'language' => $row->language,
            'decisions' => null,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ]);

        $this->answer($row, $email, $run);
        $this->statements($row, $email, $run);
    }

    private function answer(stdClass $row, stdClass $email, int $parent): void
    {
        if ($row->question === null) {
            return;
        }

        $run = $this->run($row, [
            'parent_id' => $parent,
            'root_id' => $parent,
            'kind' => 'answer',
            'trigger' => 'mail',
            'email_id' => $row->email_id,
            'title' => $this->title($email->subject),
            'status' => 'done',
            'outcome' => in_array($row->outcome, ['answered', 'not_found', 'suggested', 'unsure'], true) ? $row->outcome : ($row->answer === null ? 'not_found' : 'answered'),
            'started_at' => $row->created_at,
            'worked_at' => $row->processed_at ?? $row->updated_at,
            'finished_at' => $row->processed_at ?? $row->updated_at,
        ]);

        $this->answerRuns[(int) $row->email_id] = $run;

        DB::table('answers')->insert([
            'id' => $row->id,
            'account_id' => $row->account_id,
            'run_id' => $run,
            'question' => $row->question,
            'language' => $row->language,
            'answer' => $row->answer,
            'confidence' => $row->answer_confidence,
            'gaps' => $row->answer_gaps,
            'citations' => $row->citations,
            'rating' => $row->rating,
            'rating_note' => $row->rating_note,
            'rated_at' => $row->rated_at,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
        ]);
    }

    private function statements(stdClass $row, stdClass $email, int $parent): void
    {
        $statements = $this->json($row->statements);

        if ($statements === []) {
            return;
        }

        $requests = array_column($this->json($row->sender_feedback), null, 'statement');
        $reviews = array_column($statements, 'review');
        $verdicts = array_column($statements, 'verdict');
        $pending = in_array('pending', $reviews, true);
        $asked = array_filter($requests, fn (array $request): bool => ($request['handled_at'] ?? null) === null) !== [];

        $run = $this->run($row, [
            'parent_id' => $parent,
            'root_id' => $parent,
            'kind' => 'learn',
            'trigger' => 'mail',
            'email_id' => $row->email_id,
            'title' => $this->title($email->subject),
            'status' => $pending || $asked ? 'action_required' : 'done',
            'outcome' => match (true) {
                ! $pending && in_array('approved', $reviews, true) => 'published',
                ! $pending && in_array('rejected', $reviews, true) => 'rejected',
                in_array('conflict', $verdicts, true) => 'conflict',
                in_array('new', $verdicts, true) => 'added',
                default => 'duplicate',
            },
            'started_at' => $row->created_at,
            'worked_at' => $row->processed_at ?? $row->updated_at,
            'finished_at' => $pending || $asked ? null : ($row->processed_at ?? $row->updated_at),
        ]);

        $this->learnRuns[(int) $row->email_id] = $run;

        foreach (array_values($statements) as $index => $statement) {
            $request = $requests[$index] ?? null;

            DB::table('statements')->insert([
                'account_id' => $row->account_id,
                'run_id' => $run,
                'position' => $index,
                'statement' => $statement['statement'],
                'content_hash' => hash('sha256', mb_strtolower((string) preg_replace('/\s+/u', ' ', (string) $statement['statement']))),
                'subject' => isset($statement['subject']) ? mb_substr((string) $statement['subject'], 0, 250) : null,
                'valid_from' => $statement['valid_from'] ?? null,
                'flag' => $statement['flag'] ?? null,
                'from_history' => (bool) ($statement['from_history'] ?? false),
                'verdict' => $statement['verdict'],
                'fact_id' => $this->own('knowledge_facts', $statement['fact_id'] ?? null, $row->account_id),
                'existing_fact_id' => $this->own('knowledge_facts', $statement['existing_fact_id'] ?? null, $row->account_id),
                'existing_statement' => $statement['existing_statement'] ?? null,
                'explanation' => $statement['explanation'] ?? null,
                'review' => $statement['review'] ?? null,
                'reviewed_by_user_id' => $this->user($statement['reviewed_by'] ?? null),
                'reviewed_at' => $this->time($statement['reviewed_at'] ?? null),
                'by_sender' => (bool) ($statement['by_sender'] ?? false),
                'sender_choice' => $request['choice'] ?? null,
                'sender_correction' => $request['correction'] ?? null,
                'sender_requested_at' => $this->time($request['at'] ?? null),
                'sender_handled_at' => $this->time($request['handled_at'] ?? null),
                'created_at' => $row->created_at,
                'updated_at' => $row->updated_at,
            ]);
        }

        if ($pending) {
            $this->waiting($row->account_id, $run, 'confirm_statements', $row->processed_at ?? $row->updated_at);
        }

        if ($asked) {
            $this->waiting($row->account_id, $run, 'confirm_sender_request', $row->updated_at);
        }
    }

    private function versions(): void
    {
        DB::table('document_versions')->orderBy('id')->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                $document = DB::table('documents')->where('id', $row->document_id)->first();
                $source = DB::table('document_sources')->where('document_version_id', $row->id)->orderBy('id')->first();
                $mailed = $source?->kind === 'mail' && $source->email_id !== null;
                $parent = $mailed ? ($this->readRuns[(int) $source->email_id] ?? null) : null;
                $published = $row->approved_at !== null;
                $settled = in_array($row->status, ['searchable', 'review', 'ready', 'rejected'], true);

                $batch = DB::table('document_processing_steps')
                    ->where('document_version_id', $row->id)
                    ->where('step', 'enrich')
                    ->where('status', 'running')
                    ->whereNotNull('provider_batch_id')
                    ->exists();

                $status = match (true) {
                    $row->status === 'failed' => 'failed',
                    $row->status === 'review' => 'action_required',
                    $settled => 'done',
                    // A batch is out: collecting it goes on.
                    $batch => 'running',
                    // Was underway: runs:resume starts it again.
                    default => 'queued',
                };

                $run = $this->run($row, [
                    'parent_id' => $parent,
                    'root_id' => $parent,
                    'kind' => 'learn',
                    'trigger' => match (true) {
                        ! $mailed => 'upload',
                        $document?->type === 'correspondence' => 'thread',
                        default => 'attachment',
                    },
                    'triggered_by_user_id' => $mailed ? null : $row->uploaded_by_user_id,
                    'document_version_id' => $row->id,
                    'title' => $this->title($row->original_filename),
                    'status' => $status,
                    'outcome' => match (true) {
                        $row->status === 'rejected' => 'rejected',
                        $row->status === 'review' => 'added',
                        $settled && $published => 'published',
                        default => null,
                    },
                    'error' => $row->status === 'rejected' ? null : $row->error,
                    'started_at' => $row->created_at,
                    'worked_at' => $settled ? ($row->processed_at ?? $row->updated_at) : null,
                    'finished_at' => in_array($status, ['done', 'failed'], true) ? ($row->processed_at ?? $row->updated_at) : null,
                ]);

                $this->versionRuns[(int) $row->id] = $run;

                foreach (DB::table('document_processing_steps')->where('document_version_id', $row->id)->orderBy('id')->get() as $step) {
                    $meta = $this->json($step->meta);

                    DB::table('run_steps')->insert([
                        'account_id' => $step->account_id,
                        'run_id' => $run,
                        'step' => $step->step,
                        'status' => $step->status,
                        'attempts' => $step->attempts,
                        'started_at' => $step->started_at,
                        'finished_at' => $step->finished_at,
                        'error' => $step->error,
                        'provider_batch_id' => $step->provider_batch_id,
                        // Embedded before: what comes after it failing leaves it usable.
                        'meta' => json_encode($step->step === 'embed' && ($settled || $batch) ? [...$meta, 'settled' => true] : ($meta === [] ? new stdClass : $meta)),
                        'created_at' => $step->created_at,
                        'updated_at' => $step->updated_at,
                    ]);
                }

                if ($status === 'action_required') {
                    $this->waiting($row->account_id, $run, 'confirm_publish', $row->processed_at ?? $row->updated_at);
                }

                if ($row->status === 'rejected') {
                    DB::table('document_versions')->where('id', $row->id)->update(['rejected_at' => $row->updated_at, 'rejection_reason' => $row->error]);
                }
            }
        });
    }

    /**
     * What was decided about attachments, off the mail's own list of them.
     */
    private function attachments(): void
    {
        DB::table('emails')->whereNotNull('attachments')->orderBy('id')->select(['id', 'account_id', 'attachments', 'created_at', 'updated_at'])->chunkById(200, function ($rows): void {
            foreach ($rows as $row) {
                $attachments = $this->json($row->attachments);
                $decided = false;

                foreach (array_values($attachments) as $position => $attachment) {
                    if (($attachment['decision'] ?? null) === null && ($attachment['sha256'] ?? null) === null) {
                        continue;
                    }

                    $decided = true;
                    DB::table('email_attachments')->insert([
                        'account_id' => $row->account_id,
                        'email_id' => $row->id,
                        'position' => $position,
                        'part_id' => $attachment['part_id'] ?? null,
                        'sha256' => $attachment['sha256'] ?? null,
                        'decision' => $attachment['decision'] ?? null,
                        'reason' => $attachment['reason'] ?? null,
                        'document_version_id' => $this->own('document_versions', $attachment['document_version_id'] ?? null, $row->account_id),
                        'run_id' => $this->readRuns[(int) $row->id] ?? null,
                        'created_at' => $row->created_at,
                        'updated_at' => $row->updated_at,
                    ]);
                }

                if ($decided) {
                    DB::table('emails')->where('id', $row->id)->update(['attachments' => json_encode(array_map(
                        fn (array $attachment): array => array_diff_key($attachment, array_flip(['sha256', 'decision', 'reason', 'document_version_id'])),
                        $attachments,
                    ))]);
                }
            }
        });
    }

    /**
     * Replies: each says which run it was for, and one from before mail was
     * logged gets its entry. Never as still to be sent: adoption:send would.
     */
    private function replies(): void
    {
        foreach (DB::table('outbound_mails')->whereIn('kind', ['answer', 'not_found', 'conflict'])->whereNotNull('email_id')->get(['id', 'email_id', 'kind']) as $mail) {
            $runs = $mail->kind === 'conflict' ? $this->learnRuns : $this->answerRuns;
            DB::table('outbound_mails')->where('id', $mail->id)->update(['run_id' => $runs[(int) $mail->email_id] ?? $this->readRuns[(int) $mail->email_id] ?? null]);
        }

        $unlogged = DB::table('email_interpretations')
            ->where('reply_status', '!=', 'none')
            ->whereNotExists(fn ($query) => $query->from('outbound_mails')
                ->whereColumn('outbound_mails.email_id', 'email_interpretations.email_id')
                ->whereIn('outbound_mails.kind', ['answer', 'not_found', 'conflict']))
            ->get();

        foreach ($unlogged as $row) {
            $email = DB::table('emails')->where('id', $row->email_id)->first();
            $recipients = $this->json($row->reply_recipients);
            $kind = match ($row->outcome) {
                'conflict' => 'conflict',
                'not_found' => 'not_found',
                default => 'answer',
            };
            $runs = $kind === 'conflict' ? $this->learnRuns : $this->answerRuns;

            DB::table('outbound_mails')->insert([
                'account_id' => $row->account_id,
                'mailbox_id' => $email->mailbox_id,
                'colleague_id' => $email->colleague_id,
                'email_id' => $row->email_id,
                'run_id' => $runs[(int) $row->email_id] ?? $this->readRuns[(int) $row->email_id] ?? null,
                'kind' => $kind,
                'status' => match ($row->reply_status) {
                    'sent' => 'sent',
                    'blocked' => 'skipped',
                    default => 'failed',
                },
                'skip_reason' => $row->reply_status === 'blocked' ? 'not_allowed' : null,
                'recipient' => (string) ($recipients[0] ?? $email->from_email ?? ''),
                'cc' => count($recipients) > 1 ? json_encode(array_slice($recipients, 1)) : null,
                'subject' => $this->title(trim('Re: '.$email->subject)),
                'text' => (string) $row->reply_text,
                'html' => '',
                'provider_message_id' => $row->reply_provider_message_id,
                'provider_thread_id' => $email->provider_thread_id,
                'error' => $row->reply_status === 'sent' ? null : $row->error,
                'sent_at' => $row->replied_at,
                'created_at' => $row->replied_at ?? $row->processed_at ?? $row->updated_at,
                'updated_at' => $row->updated_at,
            ]);
        }
    }

    private function usage(): void
    {
        foreach ([
            'mail_answer' => $this->answerRuns,
            'mail_conflicts' => $this->learnRuns,
            'embed' => $this->learnRuns,
            'mail_classify' => $this->readRuns,
        ] as $step => $runs) {
            foreach ($runs as $email => $run) {
                DB::table('ai_usage_records')->where('subject_type', 'email')->where('subject_id', $email)->where('step', $step)->update(['run_id' => $run]);
            }
        }

        foreach ($this->versionRuns as $version => $run) {
            DB::table('ai_usage_records')->where('subject_type', 'document_version')->where('subject_id', $version)->update(['run_id' => $run]);
        }
    }

    /**
     * Where the mails stand now, by what they set off (RunLedger).
     */
    private function settle(): void
    {
        foreach ($this->readRuns as $run) {
            $read = DB::table('runs')->where('id', $run)->first();
            $children = DB::table('runs')->where('parent_id', $run)->get(['kind', 'email_id', 'status', 'outcome']);

            if ($read?->worked_at === null || $children->isEmpty()) {
                continue;
            }

            $statuses = $children->pluck('status')->all();
            $status = match (true) {
                array_intersect(['queued', 'running'], $statuses) !== [] => 'running',
                in_array('action_required', $statuses, true) => 'action_required',
                in_array('failed', $statuses, true) => 'failed',
                default => 'done',
            };

            // Decided on since: the reading says so too.
            $learned = $children->first(fn (stdClass $child): bool => $child->kind === 'learn' && $child->email_id !== null);
            $documents = $children->filter(fn (stdClass $child): bool => $child->kind === 'learn' && $child->email_id === null)->pluck('outcome');
            $outcome = match (true) {
                in_array($read->outcome, ['added', 'conflict'], true) && $learned !== null => $learned->outcome,
                $read->outcome === 'added' && $documents->contains('added') => 'added',
                $read->outcome === 'added' && $documents->contains('published') => 'published',
                $read->outcome === 'added' && $documents->contains('rejected') => 'rejected',
                default => $read->outcome,
            };

            DB::table('runs')->where('id', $run)->update([
                'status' => $status,
                'outcome' => $outcome,
                'finished_at' => in_array($status, ['done', 'failed'], true) ? $read->finished_at : null,
            ]);
        }
    }

    /**
     * Nothing was left behind.
     */
    private function check(): void
    {
        $same = [
            'answers' => [DB::table('answers')->count(), DB::table('email_interpretations')->whereIn('id', DB::table('answers')->select('id'))->count()],
            'versions' => [DB::table('document_versions')->count(), count($this->versionRuns)],
            'steps' => [DB::table('document_processing_steps')->count(), DB::table('run_steps')->where('requires_confirmation', false)->count()],
            'mails' => [
                DB::table('email_interpretations')->count(),
                count($this->readRuns) + DB::table('email_interpretations')->join('emails', 'emails.id', '=', 'email_interpretations.email_id')->whereNotNull('emails.skip_reason')->count(),
            ],
            'answered mails' => [
                DB::table('email_interpretations')->whereNotNull('answer')->count(),
                DB::table('answers')->whereNotNull('answer')->count(),
            ],
        ];

        foreach ($same as $what => [$before, $after]) {
            if ($before !== $after) {
                throw new RuntimeException("Moving to runs does not add up for {$what}: {$before} before, {$after} after. Nothing was changed.");
            }
        }
    }

    private function drop(): void
    {
        Schema::drop('email_interpretations');
        Schema::drop('document_processing_steps');
        Schema::table('document_versions', function (Blueprint $table) {
            $table->dropIndex(['account_id', 'status']);
            $table->dropColumn(['status', 'error']);
        });
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function run(stdClass $row, array $values): int
    {
        return (int) DB::table('runs')->insertGetId([
            'account_id' => $row->account_id,
            'created_at' => $row->created_at,
            'updated_at' => $row->updated_at,
            ...$values,
        ]);
    }

    private function waiting(int $account, int $run, string $step, ?string $since): void
    {
        DB::table('run_steps')->insert([
            'account_id' => $account,
            'run_id' => $run,
            'step' => $step,
            'status' => 'waiting',
            'attempts' => 1,
            'started_at' => $since,
            'requires_confirmation' => true,
            'asked' => 'admins',
            'channel' => 'app',
            'created_at' => $since,
            'updated_at' => $since,
        ]);
    }

    private function own(string $table, mixed $id, int $account): ?int
    {
        return $id !== null && DB::table($table)->where('id', $id)->where('account_id', $account)->exists() ? (int) $id : null;
    }

    private function user(mixed $id): ?int
    {
        return $id !== null && DB::table('users')->where('id', $id)->exists() ? (int) $id : null;
    }

    private function time(mixed $value): ?string
    {
        return is_string($value) ? date('Y-m-d H:i:s', (int) strtotime($value)) : null;
    }

    private function title(?string $title): ?string
    {
        return filled($title) ? mb_substr((string) $title, 0, 250) : null;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function json(mixed $value): array
    {
        $decoded = is_string($value) ? json_decode($value, true) : null;

        return is_array($decoded) ? $decoded : [];
    }
};
