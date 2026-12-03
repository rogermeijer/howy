<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\CorrectionAnswer;
use App\Enums\CorrectionStatus;
use App\Enums\EntityOrigin;
use App\Jobs\Knowledge\RefreshEntitySummaries;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\KnowledgeCorrection;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeTopic;
use App\Models\Statement;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Says what something is about, and reads it back. A thread's entities are
 * those of all its mails; a mail says it for itself.
 */
class EntityLinks
{
    public function link(Entity $entity, Statement|KnowledgeFact|DocumentVersion|Email|KnowledgeTopic $target, EntityOrigin $origin = EntityOrigin::Manual, ?User $by = null): EntityLink
    {
        $link = EntityLink::query()->firstOrCreate(
            ['entity_id' => $entity->id, $this->column($target) => $target->getKey()],
            ['origin' => $origin, 'created_by_user_id' => $by?->id],
        );

        // A person said so too: that is what it goes by from then on.
        if ($origin === EntityOrigin::Manual && $link->origin !== EntityOrigin::Manual) {
            $link->update(['origin' => EntityOrigin::Manual, 'created_by_user_id' => $by?->id]);
        }

        $this->changed($entity);

        return $link;
    }

    /**
     * It is not about that. A thread is one thing: said of one of its mails,
     * it goes for all of them.
     */
    public function unlink(EntityLink $link): void
    {
        $entity = $link->entity;
        $email = $link->email;

        if ($email !== null) {
            EntityLink::query()
                ->where('entity_id', $entity->id)
                ->whereIn('email_id', Email::query()->where('mailbox_id', $email->mailbox_id)->where('provider_thread_id', $email->provider_thread_id)->select('id'))
                ->delete();
        }

        $link->delete();
        $this->changed($entity);
    }

    /**
     * A person said it is not about this: Howy does not link it again by
     * itself. A document's answer goes for every version of it, and for its
     * facts when they went along; a mail's for its whole thread.
     */
    public function denied(int $entityId, KnowledgeFact|DocumentVersion|Email $target): bool
    {
        return KnowledgeCorrection::query()
            ->where('entity_id', $entityId)
            ->where('status', CorrectionStatus::Applied)
            ->whereIn('answer', [CorrectionAnswer::Other, CorrectionAnswer::Company])
            ->where(fn ($query) => match (true) {
                $target instanceof KnowledgeFact => $query
                    ->where('knowledge_fact_id', $target->id)
                    ->when($target->document_id !== null, fn ($query) => $query->orWhere(fn ($query) => $query->where('document_id', $target->document_id)->where('with_facts', true))),
                $target instanceof DocumentVersion => $query->where('document_id', $target->document_id),
                default => $query->whereIn('email_id', Email::query()->where('mailbox_id', $target->mailbox_id)->where('provider_thread_id', $target->provider_thread_id)->select('id')),
            })
            ->exists();
    }

    /**
     * Something about it changed: its overview is rewritten.
     */
    public function changed(Entity ...$entities): void
    {
        Entity::query()->whereKey(array_map(fn (Entity $entity): int => $entity->id, $entities))->update(['summary_stale' => true]);

        RefreshEntitySummaries::dispatchOnCommit();
    }

    /**
     * A new version is published: what people and identifiers said of the one
     * before holds for it too.
     */
    public function carryOver(DocumentVersion $previous, DocumentVersion $version): void
    {
        $links = $previous->entityLinks()->whereIn('origin', [EntityOrigin::Manual, EntityOrigin::Identifier])->with('entity')->get();

        foreach ($links as $link) {
            EntityLink::query()->firstOrCreate(
                ['entity_id' => $link->entity_id, 'document_version_id' => $version->id],
                ['origin' => $link->origin, 'confidence' => $link->confidence, 'created_by_user_id' => $link->created_by_user_id],
            );
        }
    }

    /**
     * What something is about, as chips.
     *
     * @param  Collection<int, EntityLink>  $links  with their entity and its type
     * @return list<array{linkId: int, id: int, name: string, type: string}>
     */
    public function chips(Collection $links): array
    {
        return array_values($links
            ->sortBy(fn (EntityLink $link): array => [$link->entity->type->sort_order, $link->entity->name])
            ->map(fn (EntityLink $link): array => [
                'linkId' => $link->id,
                'id' => $link->entity_id,
                'name' => $link->entity->name,
                'type' => $link->entity->type->name,
            ])
            ->all());
    }

    private function column(Statement|KnowledgeFact|DocumentVersion|Email|KnowledgeTopic $target): string
    {
        return match (true) {
            $target instanceof Statement => 'statement_id',
            $target instanceof KnowledgeFact => 'knowledge_fact_id',
            $target instanceof DocumentVersion => 'document_version_id',
            $target instanceof Email => 'email_id',
            $target instanceof KnowledgeTopic => 'knowledge_topic_id',
        };
    }
}
