<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\ConfirmationResolution;
use App\Enums\CorrectionAnswer;
use App\Enums\CorrectionStatus;
use App\Enums\EntityOrigin;
use App\Enums\FactStatus;
use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Jobs\Knowledge\JudgeCorrection;
use App\Jobs\Knowledge\RefreshKnowledgeProfile;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\KnowledgeCorrection;
use App\Models\KnowledgeFact;
use App\Models\User;
use App\Services\Knowledge\KnowledgeLanguage;
use App\Services\Knowledge\Review\FactReconciler;
use App\Services\Knowledge\Review\IgnoredKnowledge;
use App\Services\Runs\RunLedger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * What a person says knowledge is about after all.
 *
 * Nothing becomes company knowledge, or another client's, by itself: what goes
 * somewhere it was not is held against what holds there first. Where nothing
 * contradicts it, it goes; where something does, the check page asks which
 * holds, and until then it stays where it was. Taking off one of several
 * links, or what a mail is about, takes nothing from anyone and is done at
 * once. What does not belong here is ignored.
 *
 * Every answer is kept: Howy does not link again what a person said it is not
 * about (EntityLinks::denied()).
 *
 * @phpstan-import-type Conflict from KnowledgeCorrection
 */
class KnowledgeCorrections
{
    public function __construct(
        private readonly EntityLinks $links,
        private readonly IgnoredKnowledge $ignored,
        private readonly FactReconciler $reconciler,
        private readonly RunLedger $ledger,
    ) {}

    /**
     * It is not about the link's entity: it is about another one, or about
     * the whole organisation, or it does not belong here.
     */
    public function correct(EntityLink $link, CorrectionAnswer $answer, ?Entity $to, bool $withFacts, User $by): KnowledgeCorrection
    {
        $link->loadMissing(['entity', 'fact', 'documentVersion.document', 'email']);

        if ($answer === CorrectionAnswer::Restore || ($answer === CorrectionAnswer::Other && ($to === null || $to->id === $link->entity_id))) {
            throw new InvalidArgumentException('Say which one it is about instead.');
        }

        return DB::transaction(function () use ($link, $answer, $to, $withFacts, $by): KnowledgeCorrection {
            if ($link->email !== null) {
                return $this->correctThread($link, $answer, $to, $by);
            }

            $target = $link->fact ?? $link->documentVersion->document ?? throw new InvalidArgumentException('Only a fact, a document or a mail can be corrected.');

            if ($answer === CorrectionAnswer::Outside) {
                return $this->ignore($target, $by, $link->entity);
            }

            $correction = $this->open($target, $by, [
                'entity_id' => $link->entity_id,
                'answer' => $answer,
                'to_entity_id' => $to?->id,
                'with_facts' => $target instanceof Document && $withFacts,
            ]);

            $facts = match (true) {
                $target instanceof KnowledgeFact => [$target->id],
                $correction->with_facts => array_map(intval(...), KnowledgeFact::query()
                    ->where('document_id', $target->id)
                    ->whereIn('status', FactStatus::live())
                    ->whereHas('entityLinks', fn ($query) => $query->where('entity_id', $link->entity_id))
                    ->orderBy('id')
                    ->pluck('id')
                    ->all()),
                default => [],
            };

            $correction->update(['fact_ids' => $facts]);

            return $this->judgeOrApply($correction, $by);
        });
    }

    /**
     * It does not belong here: kept and shown, counted nowhere.
     */
    public function ignore(KnowledgeFact|Document $target, User $by, ?Entity $notAbout = null): KnowledgeCorrection
    {
        return DB::transaction(function () use ($target, $by, $notAbout): KnowledgeCorrection {
            $correction = $this->open($target, $by, ['entity_id' => $notAbout?->id, 'answer' => CorrectionAnswer::Outside]);

            $target instanceof Document
                ? $this->ignored->ignoreDocument($target, $by)
                : $this->ignored->ignoreFact($target, $by);

            $correction->update(['status' => CorrectionStatus::Applied, 'decided_by_user_id' => $by->id, 'decided_at' => now()]);

            return $correction;
        });
    }

    /**
     * It counts again, once it is held against what holds now.
     */
    public function restore(KnowledgeFact|Document $target, User $by): KnowledgeCorrection
    {
        if (! $target->isIgnored()) {
            throw new InvalidArgumentException('Only what is ignored can be put back.');
        }

        return DB::transaction(function () use ($target, $by): KnowledgeCorrection {
            $correction = $this->open($target, $by, ['answer' => CorrectionAnswer::Restore]);
            $facts = $target instanceof Document ? $this->ignored->takenAlong($target)->map(fn (KnowledgeFact $fact): int => $fact->id)->all() : [$target->id];

            $correction->update(['fact_ids' => array_values($facts)]);

            return $this->judgeOrApply($correction, $by);
        });
    }

    /**
     * Hold what goes somewhere new against what holds there.
     *
     * @return list<Conflict>
     */
    public function judge(KnowledgeCorrection $correction): array
    {
        $facts = $this->widening($correction);
        $names = $this->names($correction, $facts);
        $open = [];

        foreach ($facts as $fact) {
            $scope = $this->scopeAfter($correction, $fact);
            $candidates = $this->reconciler->nearestIn($fact, $scope, $correction->fact_ids ?? []);

            if ($candidates !== []) {
                $open['F'.$fact->id] = [
                    'statement' => $fact->statement,
                    'valid_from' => $fact->valid_from?->toDateString(),
                    'candidates' => $candidates,
                    'about' => array_intersect_key($names, array_flip($scope)),
                ];
            }
        }

        $conflicts = [];

        foreach ($this->reconciler->check($open, KnowledgeLanguage::locale()->value, $this->subject($correction), 'fact_conflicts') as $id => $judgement) {
            if ($judgement['verdict'] === 'conflict' && $judgement['existing'] !== null) {
                $conflicts[] = ['fact' => (int) substr($id, 1), 'known' => $judgement['existing']->id, 'explanation' => $judgement['explanation'], 'holds' => $judgement['holds'], 'choice' => null];
            }
        }

        return $conflicts;
    }

    /**
     * Not judged, after trying: a person decides on each of them.
     *
     * @return list<Conflict>
     */
    public function unjudged(KnowledgeCorrection $correction): array
    {
        return array_values($this->widening($correction)
            ->map(fn (KnowledgeFact $fact): array => ['fact' => $fact->id, 'known' => null, 'explanation' => null, 'holds' => null, 'choice' => null])
            ->all());
    }

    /**
     * Judged: it goes where nothing contradicts it, else it waits.
     *
     * @param  list<Conflict>  $conflicts
     */
    public function settle(KnowledgeCorrection $correction, array $conflicts): void
    {
        if ($conflicts === []) {
            $this->apply($correction, null);

            return;
        }

        DB::transaction(function () use ($correction, $conflicts): void {
            $correction->update(['status' => CorrectionStatus::Waiting, 'conflicts' => $conflicts]);

            if ($correction->run !== null) {
                $this->ledger->wait($correction->run, RunStepType::ConfirmCorrection);
            }
        });
    }

    /**
     * What a person chose where it contradicts something: it goes and the
     * known one expires (move), it stays where it was (keep), or it is
     * ignored. Saving a choice decides nothing yet.
     */
    public function choose(KnowledgeCorrection $correction, int $factId, string $choice): void
    {
        if (! in_array($choice, ['move', 'keep', 'ignore'], true)) {
            throw new InvalidArgumentException('Unknown choice.');
        }

        DB::transaction(function () use ($correction, $factId, $choice): void {
            $correction = KnowledgeCorrection::query()->whereKey($correction->id)->lockForUpdate()->firstOrFail();

            if ($correction->status !== CorrectionStatus::Waiting) {
                throw ValidationException::withMessages(['correction' => __('This has been decided already.')]);
            }

            $conflicts = $correction->conflicts ?? [];
            $found = false;

            foreach ($conflicts as $index => $conflict) {
                if ($conflict['fact'] === $factId) {
                    $conflicts[$index]['choice'] = $choice;
                    $found = true;
                }
            }

            if (! $found) {
                throw ValidationException::withMessages(['fact_id' => __('This fact is not part of this correction.')]);
            }

            $correction->update(['conflicts' => $conflicts]);
        });
    }

    /**
     * Decided on the check page, as it was seen there.
     */
    public function approve(KnowledgeCorrection $correction, User $by, string $seen): void
    {
        DB::transaction(function () use ($correction, $by, $seen): void {
            $correction = KnowledgeCorrection::query()->whereKey($correction->id)->lockForUpdate()->firstOrFail();

            if ($correction->status !== CorrectionStatus::Waiting) {
                throw ValidationException::withMessages(['correction' => __('This has been decided already.')]);
            }

            if (! hash_equals($this->fingerprint($correction), $seen)) {
                throw ValidationException::withMessages(['seen' => __('Something changed since you opened this page. Look at it again before you approve.')]);
            }

            $this->apply($correction, $by);
        });
    }

    /**
     * It stays as it was.
     */
    public function drop(KnowledgeCorrection $correction, User $by): void
    {
        DB::transaction(function () use ($correction, $by): void {
            $correction = KnowledgeCorrection::query()->whereKey($correction->id)->lockForUpdate()->firstOrFail();

            if (! $correction->status->isOpen()) {
                throw ValidationException::withMessages(['correction' => __('This has been decided already.')]);
            }

            $correction->update(['status' => CorrectionStatus::Dropped, 'decided_by_user_id' => $by->id, 'decided_at' => now()]);

            if ($correction->run !== null) {
                $this->ledger->resolve($correction->run, RunStepType::ConfirmCorrection, ConfirmationResolution::Rejected, $by, RunOutcome::NoAction);
            }
        });
    }

    /**
     * What the page showed, so what is approved is what was seen: the
     * conflicts, what was chosen, and how the facts on both sides stand.
     */
    public function fingerprint(KnowledgeCorrection $correction): string
    {
        $conflicts = $correction->conflicts ?? [];
        $ids = [...($correction->fact_ids ?? []), ...array_filter(array_column($conflicts, 'known'))];
        $facts = KnowledgeFact::query()->whereKey($ids)->orderBy('id')->get(['id', 'status', 'statement'])->map(fn (KnowledgeFact $fact): array => [$fact->id, $fact->status->value, $fact->statement])->all();

        return hash('sha256', (string) json_encode([$correction->status->value, $conflicts, $facts]));
    }

    /**
     * Where a fact of it would stand, by what was chosen or else suggested.
     * Null: nobody chose and Howy has no suggestion.
     *
     * @param  Conflict  $conflict
     * @return 'move'|'keep'|'ignore'|null
     */
    public static function effective(array $conflict): ?string
    {
        return $conflict['choice'] ?? match ($conflict['holds']) {
            'new' => 'move',
            'known' => 'keep',
            default => null,
        };
    }

    /**
     * The facts that go somewhere they were not, and so are judged: what
     * comes back, what is about another one now, or the whole organisation.
     *
     * @return Collection<int, KnowledgeFact>
     */
    public function widening(KnowledgeCorrection $correction): Collection
    {
        return KnowledgeFact::query()
            ->with(EntityScope::LOADS)
            ->whereKey($correction->fact_ids ?? [])
            ->orderBy('id')
            ->get()
            ->filter(function (KnowledgeFact $fact) use ($correction): bool {
                // What waits is judged on its own check page.
                if ($correction->answer === CorrectionAnswer::Restore) {
                    return $fact->status === FactStatus::Ignored;
                }

                $before = EntityScope::ids($fact);
                $after = $this->scopeAfter($correction, $fact);

                return in_array($fact->status, FactStatus::live(), true)
                    && (($after === [] && $before !== []) || array_diff($after, $before) !== []);
            })
            ->values()
            ->toBase();
    }

    /**
     * What a fact is about once this is done.
     *
     * @return list<int>
     */
    public function scopeAfter(KnowledgeCorrection $correction, KnowledgeFact $fact): array
    {
        $ids = array_values(array_filter(EntityScope::ids($fact), fn (int $id): bool => $id !== $correction->entity_id));

        if ($correction->answer === CorrectionAnswer::Other && $correction->to_entity_id !== null && ! in_array($correction->to_entity_id, $ids, true)) {
            $ids[] = $correction->to_entity_id;
        }

        sort($ids);

        return $ids;
    }

    /**
     * Does it all: links swapped, what was chosen against expires, what was
     * ignored comes back.
     */
    private function apply(KnowledgeCorrection $correction, ?User $by): void
    {
        DB::transaction(function () use ($correction, $by): void {
            $correction = KnowledgeCorrection::query()->with(['entity', 'toEntity', 'document.currentVersion', 'run'])->whereKey($correction->id)->lockForUpdate()->firstOrFail();

            if (! $correction->status->isOpen()) {
                return;
            }

            $choices = [];

            foreach ($correction->conflicts ?? [] as $conflict) {
                $choices[$conflict['fact']] = [self::effective($conflict) ?? throw ValidationException::withMessages(['open' => __('Choose for every conflict what holds.')]), $conflict['known']];
            }

            $facts = KnowledgeFact::query()->with('document')->whereKey($correction->fact_ids ?? [])->orderBy('id')->get();
            $restore = collect();
            $by ??= $correction->createdBy;

            foreach ($facts as $fact) {
                [$choice, $known] = $choices[$fact->id] ?? ['move', null];

                if ($choice === 'keep') {
                    continue;
                }

                if ($choice === 'ignore') {
                    if (in_array($fact->status, FactStatus::live(), true) && $by !== null) {
                        $this->ignored->ignoreFact($fact, $by);
                    }

                    continue;
                }

                // It holds, and what it contradicts no longer does.
                if ($known !== null) {
                    KnowledgeFact::query()
                        ->whereKey($known)
                        ->whereIn('status', FactStatus::live())
                        ->update(['status' => FactStatus::Expired, 'valid_until' => now()->toDateString(), 'superseded_by_id' => $fact->id]);
                }

                if ($correction->answer === CorrectionAnswer::Restore) {
                    $restore->push($fact);

                    continue;
                }

                $this->relink($correction, $fact, $by);
            }

            if ($correction->answer === CorrectionAnswer::Restore) {
                // A document comes back whatever was decided of its facts.
                if ($correction->document !== null) {
                    $this->ignored->restoreDocument($correction->document);
                }

                $this->ignored->restoreFacts($restore);
            } elseif ($correction->document !== null) {
                foreach ($this->versionsOf($correction->document) as $version) {
                    $this->relink($correction, $version, $by);
                }
            }

            $entities = array_filter([$correction->entity, $correction->toEntity]);

            if ($entities !== []) {
                $this->links->changed(...$entities);
            }

            // What the whole organisation knows changed.
            if ($correction->answer !== CorrectionAnswer::Other) {
                RefreshKnowledgeProfile::dispatchOnCommit();
            }

            $correction->update(['status' => CorrectionStatus::Applied, 'decided_by_user_id' => $by?->id, 'decided_at' => now()]);

            if ($correction->run !== null && $correction->run->waitingStep(RunStepType::ConfirmCorrection) !== null) {
                $this->ledger->resolve($correction->run, RunStepType::ConfirmCorrection, ConfirmationResolution::Approved, $by, RunOutcome::Corrected);
            }
        });
    }

    /**
     * Not about the one it was taken to be about; about the other one if
     * that is the answer.
     */
    private function relink(KnowledgeCorrection $correction, KnowledgeFact|DocumentVersion $target, ?User $by): void
    {
        $target->entityLinks()->where('entity_id', $correction->entity_id)->delete();

        if ($correction->answer === CorrectionAnswer::Other && $correction->toEntity !== null) {
            $this->links->link($correction->toEntity, $target, EntityOrigin::Manual, $by);
        }
    }

    /**
     * What a document is about is said of its versions: the current one, and
     * those that still wait.
     *
     * @return Collection<int, DocumentVersion>
     */
    private function versionsOf(Document $document): Collection
    {
        return DocumentVersion::query()
            ->where('document_id', $document->id)
            ->whereNull('rejected_at')
            ->where(fn ($query) => $query->whereKey($document->current_version_id)->orWhereNull('approved_at'))
            ->get()
            ->toBase();
    }

    /**
     * Judged first when something goes somewhere new, else done at once.
     */
    private function judgeOrApply(KnowledgeCorrection $correction, User $by): KnowledgeCorrection
    {
        if ($this->widening($correction)->isEmpty()) {
            $this->apply($correction, $by);

            return $correction->refresh();
        }

        $run = $this->ledger->start(RunKind::Correct, RunTrigger::Manual, by: $by, title: $this->title($correction));
        $correction->update(['run_id' => $run->id]);

        DB::afterCommit(fn () => JudgeCorrection::dispatch($run->id));

        return $correction;
    }

    /**
     * What a mail is about goes for its thread, and holds nothing anyone
     * relies on: done at once.
     */
    private function correctThread(EntityLink $link, CorrectionAnswer $answer, ?Entity $to, User $by): KnowledgeCorrection
    {
        if ($answer === CorrectionAnswer::Outside) {
            throw new InvalidArgumentException('A mail is not knowledge: it cannot be ignored.');
        }

        /** @var Email $email */
        $email = $link->email;
        $this->links->unlink($link);

        if ($answer === CorrectionAnswer::Other && $to !== null) {
            $this->links->link($to, $email, EntityOrigin::Manual, $by);
        }

        return KnowledgeCorrection::create([
            'entity_id' => $link->entity_id,
            'email_id' => $email->id,
            'answer' => $answer,
            'to_entity_id' => $to?->id,
            'status' => CorrectionStatus::Applied,
            'created_by_user_id' => $by->id,
            'decided_by_user_id' => $by->id,
            'decided_at' => now(),
        ]);
    }

    /**
     * A new answer about the same thing replaces one that is still open.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function open(KnowledgeFact|Document $target, User $by, array $attributes): KnowledgeCorrection
    {
        $column = $target instanceof Document ? 'document_id' : 'knowledge_fact_id';

        $earlier = KnowledgeCorrection::query()
            ->with('run')
            ->where($column, $target->id)
            ->whereIn('status', [CorrectionStatus::Judging, CorrectionStatus::Waiting])
            ->lockForUpdate()
            ->get();

        foreach ($earlier as $correction) {
            $correction->update(['status' => CorrectionStatus::Dropped, 'decided_by_user_id' => $by->id, 'decided_at' => now()]);

            if ($correction->run !== null) {
                $this->ledger->cancel($correction->run);
            }
        }

        return KnowledgeCorrection::create([
            ...$attributes,
            $column => $target->id,
            'status' => CorrectionStatus::Judging,
            'created_by_user_id' => $by->id,
        ]);
    }

    /**
     * The names of what the facts will be about, for the conflict check.
     *
     * @param  Collection<int, KnowledgeFact>  $facts
     * @return array<int, string>
     */
    private function names(KnowledgeCorrection $correction, Collection $facts): array
    {
        $ids = $facts->flatMap(fn (KnowledgeFact $fact): array => $this->scopeAfter($correction, $fact))->unique()->values()->all();

        /** @var array<int, string> $names */
        $names = Entity::query()->whereKey($ids)->pluck('name', 'id')->all();

        return $names;
    }

    /**
     * What the cost of judging it is recorded under.
     */
    private function subject(KnowledgeCorrection $correction): Model
    {
        return $correction->document->currentVersion ?? $correction->document ?? $correction->fact ?? throw new InvalidArgumentException('A correction is about a fact or a document.');
    }

    private function title(KnowledgeCorrection $correction): string
    {
        $correction->loadMissing(['entity', 'toEntity', 'fact', 'document']);
        $what = $correction->document->title ?? Str::limit((string) $correction->fact?->statement, 80);

        return match ($correction->answer) {
            CorrectionAnswer::Other => __(':what is about :to, not :from', ['what' => $what, 'to' => $correction->toEntity->name ?? '', 'from' => $correction->entity->name ?? '']),
            CorrectionAnswer::Company => __(':what is about the whole organisation, not :from', ['what' => $what, 'from' => $correction->entity->name ?? '']),
            default => __(':what counts again', ['what' => $what]),
        };
    }
}
