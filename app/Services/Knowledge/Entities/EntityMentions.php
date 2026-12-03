<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\MentionAnswer;
use App\Models\DocumentVersion;
use App\Models\EntityMention;
use App\Models\EntityMentionTarget;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\Statement;
use Illuminate\Database\Eloquent\Builder;

/**
 * Writes down what names turned out to be, once per name per mail or upload:
 * what its text and its documents say of it is one question.
 */
class EntityMentions
{
    public function record(Run $run, MentionDraft $draft): EntityMention
    {
        $normalized = EntityNames::normalize($draft->mention);
        $there = $this->ofContribution($run, $normalized);

        if ($there !== null) {
            // Looked at again, the latest counts; of two places, the one that
            // could say something, or that shows what it is to us.
            $better = $there->run_id === $run->id
                || ($there->suggestion === null && $draft->suggestion !== null)
                || ($there->suggestion === MentionAnswer::Outside && $draft->suggestion?->isEntity() === true);

            if ($there->resolution === null && $better) {
                $there->update($this->values($draft));
            }

            return $there;
        }

        $mention = EntityMention::create(['run_id' => $run->id, 'mention' => $draft->mention, 'normalized_mention' => $normalized, ...$this->values($draft)]);
        $this->keepAnswer($mention, $run);

        return $mention;
    }

    public function about(EntityMention $mention, Statement|KnowledgeFact|DocumentVersion $target): void
    {
        EntityMentionTarget::query()->firstOrCreate([
            'entity_mention_id' => $mention->id,
            match (true) {
                $target instanceof Statement => 'statement_id',
                $target instanceof KnowledgeFact => 'knowledge_fact_id',
                default => 'document_version_id',
            } => $target->id,
        ]);
    }

    /**
     * The same name, not approved yet, in what came along with it.
     */
    private function ofContribution(Run $run, string $normalized): ?EntityMention
    {
        return EntityMention::query()
            ->where('normalized_mention', $normalized)
            ->whereNull('settled_at')
            ->whereHas('run', fn (Builder $query) => $query->whereNull('superseded_at')->where(fn (Builder $query) => $query->whereKey($run->rootKey())->orWhere('root_id', $run->rootKey())))
            ->orderBy('id')
            ->first();
    }

    /**
     * A person answered it in an earlier reading of the same, or in another
     * mail of the thread: that still stands, to be changed here.
     */
    private function keepAnswer(EntityMention $mention, Run $run): void
    {
        $email = $run->email ?? $run->root?->email;

        if ($email === null && $run->document_version_id === null) {
            return;
        }

        $earlier = EntityMention::query()
            ->whereKeyNot($mention->id)
            ->where('normalized_mention', $mention->normalized_mention)
            ->whereNotNull('resolution')
            ->whereNotNull('resolved_by_user_id')
            ->whereHas('run', fn (Builder $query) => $query
                ->when($run->document_version_id !== null, fn (Builder $query) => $query->where('document_version_id', $run->document_version_id))
                ->when($email !== null, fn (Builder $query) => $query->orWhereHas('email', fn (Builder $query) => $query
                    ->whereKey($email?->id)
                    ->when($email?->provider_thread_id !== null, fn (Builder $query) => $query->orWhere(fn (Builder $query) => $query
                        ->where('mailbox_id', $email?->mailbox_id)
                        ->where('provider_thread_id', $email?->provider_thread_id))))))
            ->latest('id')
            ->first();

        if ($earlier === null || ($earlier->answer?->isEntity() === true && $earlier->entity_id === null && $earlier->answer !== MentionAnswer::New)) {
            return;
        }

        $mention->update([
            // Approved since, a new one exists.
            'resolution' => $earlier->entity_id !== null ? MentionAnswer::Existing : $earlier->resolution,
            'chosen_entity_id' => $earlier->entity_id,
            ...$earlier->only(['chosen_type_id', 'chosen_name', 'remember', 'resolved_by_user_id', 'resolved_at']),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function values(MentionDraft $draft): array
    {
        return [
            'entity_type_id' => $draft->typeId,
            'context' => $draft->context,
            'suggestion' => $draft->suggestion,
            'certain' => $draft->certain,
            'suggested_entity_id' => $draft->entityId,
            'candidate_ids' => $draft->candidateIds,
            'new_name' => $draft->newName,
            'new_aliases' => $draft->newAliases,
            'reason' => $draft->reason,
        ];
    }
}
