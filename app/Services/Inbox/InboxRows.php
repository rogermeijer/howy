<?php

namespace App\Services\Inbox;

use App\Enums\CorrectionStatus;
use App\Enums\InboxSource;
use App\Enums\RunStatus;
use App\Models\Document;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityType;
use App\Models\KnowledgeCorrection;
use App\Models\Run;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Mail\Interpretation\InterpretationPresenter;
use App\Services\Runs\RunClaims;
use App\Services\Runs\RunError;
use App\Services\Runs\RunPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Str;

/**
 * A row of the inbox for each conversation: what it is, who it is from, what
 * it is about, what Howy did with it and what of that waits for someone.
 */
class InboxRows
{
    /** @var array<int, Run> the runs on the rows, to say for whom each learned or answered */
    private array $shown = [];

    public function __construct(
        private readonly InterpretationPresenter $interpretations,
        private readonly RunPresenter $runs,
        private readonly EntityLinks $links,
        private readonly RunClaims $claims,
    ) {}

    /**
     * In the order given.
     *
     * @param  list<string>  $keys
     * @return list<array<string, mixed>>
     */
    public function of(array $keys): array
    {
        $byPrefix = collect($keys)->groupBy(fn (string $key): string => Str::before($key, ':'));

        $rows = [
            ...$this->threads($byPrefix->get('t', collect())->merge($byPrefix->get('m', collect()))),
            ...$this->documents($byPrefix->get('d', collect())),
            ...$this->others($byPrefix->get('e', collect()), $byPrefix->get('k', collect()), $byPrefix->get('r', collect())),
        ];

        $claims = $this->claims->of($this->shown);
        $this->shown = [];

        return array_values(array_filter(array_map(function (string $key) use ($rows, $claims): ?array {
            $row = $rows[$key] ?? null;

            if ($row === null) {
                return null;
            }

            $row['runs'] = array_map(fn (array $line): array => [...$line, 'claims' => $claims[$line['id']] ?? null], $row['runs']);
            // Names that wait to be placed, once each.
            $row['unplaced'] = array_values(collect($row['runs'])->flatMap(fn (array $line): array => $line['claims']['unplaced'] ?? [])->unique('name')->all());

            return $row;
        }, $keys)));
    }

    /**
     * @param  BaseCollection<int, string>  $keys
     * @return array<string, array<string, mixed>>
     */
    private function threads(BaseCollection $keys): array
    {
        if ($keys->isEmpty()) {
            return [];
        }

        // A mail without a run is keyed by itself; its thread is the conversation.
        $single = Email::query()->whereIn('id', $keys->filter(fn (string $key): bool => str_starts_with($key, 'm:'))->map(fn (string $key): int => (int) Str::after($key, 'm:')))->get(['id', 'mailbox_id', 'provider_thread_id']);
        $threads = $keys->filter(fn (string $key): bool => str_starts_with($key, 't:'))
            ->map(fn (string $key): array => explode(':', Str::after($key, 't:'), 2))
            ->merge($single->map(fn (Email $email): array => [(string) $email->mailbox_id, $email->provider_thread_id]));

        $emails = Email::query()
            ->where(fn (Builder $query) => $threads->each(fn (array $thread) => $query->orWhere(fn (Builder $query) => $query
                ->where('mailbox_id', (int) $thread[0])
                ->where('provider_thread_id', $thread[1]))))
            ->with([...InterpretationPresenter::briefLoads(), 'entityLinks.entity.type'])
            ->oldest('received_at')
            ->oldest('id')
            ->get(['id', 'mailbox_id', 'provider_thread_id', 'subject', 'from_name', 'from_email', 'snippet', 'content_text', 'received_at', 'source', 'skip_reason', 'skip_reference_ids', 'sent_mail_id', 'has_attachments']);

        $runs = $this->rootRuns(Run::query()->whereIn('email_id', $emails->pluck('id')))->groupBy('email_id');

        $rows = [];

        foreach ($emails->groupBy(fn (Email $email): string => 't:'.$email->mailbox_id.':'.$email->provider_thread_id) as $key => $items) {
            /** @var Collection<int, Email> $items */
            $first = $items->first();
            $latest = $items->last();
            $threadRuns = $items->flatMap(fn (Email $email): Collection => $runs->get($email->id, new Collection))->values();

            $row = [
                'key' => $key,
                'type' => 'thread',
                'source' => InboxSource::Mail->value,
                'sourceLabel' => InboxSource::Mail->label(),
                'emailId' => $latest->id,
                'runId' => null,
                'title' => $first->subject ?? $latest->subject,
                'people' => $items->map(fn (Email $email): ?string => $email->senderName())->filter()->unique()->values()->all(),
                // The latest message's own words, not the history it quotes.
                'snippet' => Str::limit(Str::squish($latest->content_text ?? $latest->snippet ?? ''), 160),
                'at' => $latest->received_at?->toIso8601String(),
                'count' => $items->count(),
                'hasAttachments' => $items->contains('has_attachments', true),
                // The thread is about the latest message Howy did something with.
                'interpretation' => $items->reverse()->map(fn (Email $email): ?array => $this->interpretations->brief($email))->first(fn (?array $brief): bool => $brief !== null),
                'about' => $this->links->chips($items->flatMap(fn (Email $email): Collection => $email->entityLinks)->unique('entity_id')),
                'moving' => null,
                ...$this->work($threadRuns),
            ];

            $rows[$key] = $row;

            // Found by one of its mails, it answers to that key as well.
            foreach ($items as $email) {
                $rows['m:'.$email->id] = $row;
            }
        }

        return $rows;
    }

    /**
     * @param  BaseCollection<int, string>  $keys
     * @return array<string, array<string, mixed>>
     */
    private function documents(BaseCollection $keys): array
    {
        if ($keys->isEmpty()) {
            return [];
        }

        $ids = $keys->map(fn (string $key): int => (int) Str::after($key, 'd:'))->values();
        $documents = Document::query()->whereIn('id', $ids)->get(['id', 'title'])->keyBy('id');
        $runs = $this->rootRuns(Run::query()
            ->whereNull('email_id')
            ->whereHas('documentVersion', fn (Builder $query) => $query->whereIn('document_id', $ids))
            ->with('documentVersion.entityLinks.entity.type'))
            ->groupBy(fn (Run $run): int => (int) $run->documentVersion?->document_id);
        $moving = KnowledgeCorrection::query()
            ->with(['entity', 'toEntity'])
            ->whereIn('document_id', $ids)
            ->whereIn('status', [CorrectionStatus::Judging, CorrectionStatus::Waiting])
            ->latest('id')
            ->get()
            ->keyBy('document_id');

        $rows = [];

        foreach ($ids as $id) {
            /** @var Collection<int, Run> $documentRuns */
            $documentRuns = $runs->get($id, new Collection);
            $latest = $documentRuns->last();
            $document = $documents->get($id);

            if ($latest === null || $document === null) {
                continue;
            }

            $version = $latest->documentVersion;
            $correction = $moving->get($id);

            $rows['d:'.$id] = [
                'key' => 'd:'.$id,
                'type' => 'document',
                'source' => InboxSource::Upload->value,
                'sourceLabel' => InboxSource::Upload->label(),
                'emailId' => null,
                'runId' => $latest->id,
                'title' => $document->title,
                'people' => array_values(array_unique(array_filter($documentRuns->map(fn (Run $run): ?string => $run->triggeredBy?->name)->all()))),
                'snippet' => $version === null ? null : __('Version :number', ['number' => $version->version_number]),
                'at' => $latest->created_at?->toIso8601String(),
                'count' => 1,
                'hasAttachments' => false,
                'interpretation' => null,
                'about' => $version === null ? [] : $this->links->chips($version->entityLinks),
                'moving' => $correction === null ? null : $this->moving($correction),
                ...$this->work($documentRuns),
            ];
        }

        return $rows;
    }

    /**
     * Finding what is known about one, finding it for a kind, and runs of their own.
     *
     * @param  BaseCollection<int, string>  $entities
     * @param  BaseCollection<int, string>  $types
     * @param  BaseCollection<int, string>  $own
     * @return array<string, array<string, mixed>>
     */
    private function others(BaseCollection $entities, BaseCollection $types, BaseCollection $own): array
    {
        $entityIds = $entities->map(fn (string $key): int => (int) Str::after($key, 'e:'))->values();
        $typeIds = $types->map(fn (string $key): int => (int) Str::after($key, 'k:'))->values();
        $runIds = $own->map(fn (string $key): int => (int) Str::after($key, 'r:'))->values();

        if ($entityIds->isEmpty() && $typeIds->isEmpty() && $runIds->isEmpty()) {
            return [];
        }

        $runs = $this->rootRuns(Run::query()->whereNull('email_id')->whereNull('document_version_id')->where(fn (Builder $query) => $query
            ->whereIn('id', $runIds)
            ->orWhere(fn (Builder $query) => $query->whereNull('entity_type_id')->whereIn('entity_id', $entityIds))
            ->orWhere(fn (Builder $query) => $query->whereNull('entity_id')->whereIn('entity_type_id', $typeIds))));
        $named = Entity::query()->with('type')->whereIn('id', $entityIds)->get()->keyBy('id');
        $kinds = EntityType::query()->whereIn('id', $typeIds)->get()->keyBy('id');
        $corrections = KnowledgeCorrection::query()->with(['entity', 'toEntity', 'fact', 'document'])->whereIn('run_id', $runIds)->get()->keyBy('run_id');

        $rows = [];

        foreach ($runs->groupBy(fn (Run $run): string => match (true) {
            $run->entity_id !== null => 'e:'.$run->entity_id,
            $run->entity_type_id !== null => 'k:'.$run->entity_type_id,
            default => 'r:'.$run->id,
        }) as $key => $items) {
            /** @var Collection<int, Run> $items */
            $latest = $items->last();
            $entity = $latest->entity_id === null ? null : $named->get($latest->entity_id);
            $kind = $latest->entity_type_id === null ? null : $kinds->get($latest->entity_type_id);
            $correction = $corrections->get($latest->id);

            $rows[$key] = [
                'key' => $key,
                'type' => 'run',
                'source' => InboxSource::Manual->value,
                'sourceLabel' => $latest->trigger->label(),
                'emailId' => null,
                'runId' => $latest->id,
                'title' => $latest->title ?? $latest->kind->label(),
                'people' => array_values(array_unique(array_filter($items->map(fn (Run $run): ?string => $run->triggeredBy?->name)->all()))),
                'snippet' => $correction->fact->statement ?? $correction->document->title ?? null,
                'at' => $latest->created_at?->toIso8601String(),
                'count' => 1,
                'hasAttachments' => false,
                'interpretation' => null,
                'about' => match (true) {
                    $entity !== null => [['linkId' => null, 'id' => $entity->id, 'name' => $entity->name, 'type' => $entity->type->name]],
                    $kind !== null => [['linkId' => null, 'id' => null, 'name' => $kind->name, 'type' => __('every one')]],
                    default => [],
                },
                'moving' => $correction === null ? null : $this->moving($correction),
                ...$this->work($items),
            ];
        }

        return $rows;
    }

    /**
     * Current runs that nothing else set off, oldest first, with what they set off.
     *
     * @param  Builder<Run>  $query
     * @return Collection<int, Run>
     */
    private function rootRuns(Builder $query): Collection
    {
        return $query
            ->current()
            ->whereNull('parent_id')
            ->with([...RunPresenter::loads(), 'currentChildren.steps', 'currentChildren.documentVersion.document'])
            ->orderBy('id')
            ->get();
    }

    /**
     * What Howy did in a conversation: the latest run and what it set off, and
     * anything else of it that waits or failed; and the first thing that waits
     * for someone, or else that failed.
     *
     * @param  BaseCollection<int, Run>  $roots  oldest first
     * @return array{runs: list<array<string, mixed>>, waiting: array<string, mixed>|null, failed: array<string, mixed>|null}
     */
    private function work(BaseCollection $roots): array
    {
        $latest = $roots->last();
        $shown = $roots->filter(fn (Run $run): bool => $run->is($latest) || in_array($run->status, [RunStatus::ActionRequired, RunStatus::Failed], true));

        $lines = [];
        $waiting = null;
        $failed = null;

        foreach ($shown as $root) {
            foreach ([$root, ...$root->currentChildren->sortBy('id')->all()] as $run) {
                $line = $this->runs->run($run);
                $this->shown[$run->id] = $run;

                $lines[] = [
                    'id' => $run->id,
                    'kind' => $run->kind->value,
                    'kindLabel' => $run->kind->label(),
                    // A document says which; a mail is the row itself.
                    'title' => $run->document_version_id !== null && $run->parent_id !== null ? $run->documentVersion?->document->title : null,
                    'status' => $run->status->value,
                    'statusLabel' => $run->status->label(),
                    'outcome' => $run->outcome?->value,
                    'outcomeLabel' => $run->outcome?->label(),
                ];

                $waiting ??= $line['waitsFor'] === null ? null : ['runId' => $run->id, 'step' => $line['waitsFor']];

                if ($failed === null && $run->status === RunStatus::Failed) {
                    $failed = ['runId' => $run->id, 'error' => RunError::shown($run->error), 'canRerun' => $line['canRerun']];
                }
            }
        }

        // A run that waits for its document says so through the document's own run.
        if ($waiting === null && $roots->contains(fn (Run $run): bool => $run->status === RunStatus::ActionRequired)) {
            $root = $roots->first(fn (Run $run): bool => $run->status === RunStatus::ActionRequired);
            $waiting = ['runId' => $root->id, 'step' => null];
        }

        return ['runs' => $lines, 'waiting' => $waiting, 'failed' => $failed];
    }

    /**
     * Where a correction moves it, while that is still judged or waits.
     *
     * @return array{from: string|null, to: string|null}
     */
    private function moving(KnowledgeCorrection $correction): array
    {
        return [
            'from' => $correction->entity?->name,
            // Nothing is the whole organisation.
            'to' => $correction->toEntity?->name,
        ];
    }
}
