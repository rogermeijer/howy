<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\EntityIdentifierKind;
use App\Enums\EntityOrigin;
use App\Enums\EntityStatus;
use App\Enums\FactStatus;
use App\Enums\MentionAnswer;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityIdentifier;
use App\Models\EntityLink;
use App\Models\EntityMention;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Services\Knowledge\Ai\Agents\EntityMatchJudge;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\KnowledgeLanguage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Goes through what is known already, part by part, for what is about a client
 * or project, or any of a kind. A domain, address or code says so by itself; a
 * name is judged, and where that is not sure someone is asked. Only what is
 * published; nothing new is made, and nothing changes before an answer.
 */
class ExistingKnowledge
{
    /** In this order; a run goes on where it left off. */
    public const array PARTS = ['facts', 'documents', 'mails'];

    private const int BATCH = 200;

    public function __construct(
        private readonly AiGateway $ai,
        private readonly EntityMentions $mentions,
        private readonly EntityLinks $links,
    ) {}

    /**
     * One batch of a part, after the id it got to.
     *
     * @return array{next: int|null, looked: int, linked: int, asked: int} next is null when the part is through
     */
    public function batch(Run $run, string $part, int $after): array
    {
        $matcher = $this->matcher($run);
        $items = match ($part) {
            'facts' => $this->facts($after),
            'documents' => $this->documents($after),
            default => $this->emails($after),
        };

        $linked = 0;
        /** @var list<array{model: KnowledgeFact|DocumentVersion|Email, entity: Entity, text: string, as: string}> $open */
        $open = [];

        foreach ($items as $item) {
            foreach ($matcher->match($this->textOf($item), $item instanceof Email ? $this->addressesOf($item) : []) as $id => $match) {
                // Linked already, or a person said it is not about it.
                if ($this->isLinked($id, $item) || $this->links->denied($id, $item)) {
                    continue;
                }

                /** @var Entity $entity */
                $entity = $matcher->entities->get($id);

                if ($match['how'] === 'identifier') {
                    $this->link($run, $entity, $item, EntityOrigin::Identifier, null);
                    $linked++;
                } else {
                    $open[] = ['model' => $item, 'entity' => $entity, 'text' => $this->excerpt($item, $match['as']), 'as' => $match['as']];
                }
            }
        }

        $asked = 0;

        if ($this->ai->enabled()) {
            foreach (array_chunk($open, max(1, (int) config('knowledge.entities.backfill_group_size'))) as $group) {
                [$sure, $unsure] = $this->judge($run, $group);
                $linked += $sure;
                $asked += $unsure;
            }
        }

        return [
            'next' => $items->count() < self::BATCH ? null : (int) $items->max('id'),
            'looked' => $items->count(),
            'linked' => $linked,
            'asked' => $asked,
        ];
    }

    /**
     * What a run linked goes again.
     */
    public function undo(Run $run, EntityLinks $links): int
    {
        $made = EntityLink::query()->where('run_id', $run->id);
        $entities = Entity::query()->whereKey((clone $made)->pluck('entity_id')->unique())->get();
        $count = $made->delete();

        if ($entities->isNotEmpty()) {
            $links->changed(...$entities->all());
        }

        return $count;
    }

    private function matcher(Run $run): EntityMatcher
    {
        return new EntityMatcher(Entity::query()
            ->with(['identifiers', 'type'])
            ->where('status', EntityStatus::Active)
            ->when($run->entity_id !== null, fn (Builder $query) => $query->whereKey($run->entity_id))
            ->when($run->entity_id === null, fn (Builder $query) => $query->where('entity_type_id', $run->entity_type_id))
            ->get()
            ->keyBy('id')
            ->toBase());
    }

    /**
     * @return Collection<int, KnowledgeFact>
     */
    private function facts(int $after): Collection
    {
        return KnowledgeFact::query()
            ->whereIn('status', FactStatus::live())
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get();
    }

    /**
     * @return Collection<int, DocumentVersion>
     */
    private function documents(int $after): Collection
    {
        return DocumentVersion::query()
            ->with(['document', 'summary'])
            ->whereHas('document', fn (Builder $query) => $query->whereColumn('documents.current_version_id', 'document_versions.id')->whereNull('documents.ignored_at'))
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get();
    }

    /**
     * @return Collection<int, Email>
     */
    private function emails(int $after): Collection
    {
        return Email::query()
            // Only what Howy read: the rest is no knowledge.
            ->whereHas('readRun')
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit(self::BATCH)
            ->get();
    }

    private function textOf(KnowledgeFact|DocumentVersion|Email $item): string
    {
        return match (true) {
            $item instanceof KnowledgeFact => $item->statement,
            $item instanceof Email => $item->subject."\n".Str::limit((string) ($item->content_text ?? $item->body_text ?? $item->snippet), 12000, ''),
            default => implode("\n", [
                $item->document->title,
                $item->original_filename,
                $item->summary->text ?? '',
                DocumentSection::query()->where('document_version_id', $item->id)->pluck('heading')->filter()->implode("\n"),
            ]),
        };
    }

    /**
     * @return list<string>
     */
    private function addressesOf(Email $email): array
    {
        return array_values(array_filter([$email->from_email, ...array_column($email->to ?? [], 'email'), ...array_column($email->cc ?? [], 'email')]));
    }

    /**
     * What the name stands in, short enough to judge many at once.
     */
    private function excerpt(KnowledgeFact|DocumentVersion|Email $item, string $name): string
    {
        $text = Str::squish($this->textOf($item));

        return $item instanceof KnowledgeFact ? $text : (Str::excerpt($text, $name, ['radius' => 250]) ?? Str::limit($text, 500));
    }

    private function isLinked(int $entityId, KnowledgeFact|DocumentVersion|Email $item): bool
    {
        return EntityLink::query()
            ->where('entity_id', $entityId)
            ->when($item instanceof KnowledgeFact, fn ($query) => $query->where('knowledge_fact_id', $item->id))
            ->when($item instanceof DocumentVersion, fn ($query) => $query->where('document_version_id', $item->id))
            ->when($item instanceof Email, fn ($query) => $query->where('email_id', $item->id))
            ->exists();
    }

    private function link(Run $run, Entity $entity, Model $item, EntityOrigin $origin, ?float $confidence): void
    {
        EntityLink::create([
            'entity_id' => $entity->id,
            match (true) {
                $item instanceof KnowledgeFact => 'knowledge_fact_id',
                $item instanceof DocumentVersion => 'document_version_id',
                default => 'email_id',
            } => $item->getKey(),
            'origin' => $origin,
            'confidence' => $confidence,
            'run_id' => $run->id,
        ]);

        Entity::query()->whereKey($entity->id)->update(['summary_stale' => true]);
    }

    /**
     * @param  list<array{model: KnowledgeFact|DocumentVersion|Email, entity: Entity, text: string, as: string}>  $group
     * @return array{int, int} how many were linked, and asked about
     */
    private function judge(Run $run, array $group): array
    {
        $keys = [];

        foreach ($group as $item) {
            $keys[$item['entity']->id] ??= 'K'.(count($keys) + 1);
        }

        $entities = collect($group)->pluck('entity')->unique('id')->map(fn (Entity $entity): string => "  <entity id=\"{$keys[$entity->id]}\" kind=\"".e($entity->type->name).'" name="'.e($entity->name).'" also="'
            .e($entity->identifiers->filter(fn (EntityIdentifier $identifier): bool => $identifier->kind === EntityIdentifierKind::Alias)->pluck('value')->implode(', ')).'">'
            .$entity->description.'</entity>')->implode("\n");

        $items = collect($group)->map(fn (array $item, int $index): string => '  <item id="N'.($index + 1)."\" entity=\"{$keys[$item['entity']->id]}\">".$item['text'].'</item>')->implode("\n");

        $result = $this->ai->structured(
            new EntityMatchJudge,
            EntityPrompt::mask(KnowledgeLanguage::instruction()."\n\n<entities>\n{$entities}\n</entities>\n\n<items>\n{$items}\n</items>"),
            'entity_backfill',
        );

        $judged = collect((array) ($result['items'] ?? []))->filter(fn (mixed $item): bool => is_array($item))->keyBy(fn (array $item): string => (string) ($item['id'] ?? ''));
        $linked = 0;
        $asked = 0;

        foreach ($group as $index => $item) {
            $verdict = $judged->get('N'.($index + 1));
            $confidence = max(0, min(1, (float) ($verdict['confidence'] ?? 0)));

            if ($confidence >= (float) config('knowledge.entities.backfill_min_confidence')) {
                $this->link($run, $item['entity'], $item['model'], EntityOrigin::Ai, $confidence);
                $linked++;
            } elseif ($confidence >= (float) config('knowledge.entities.backfill_ask_confidence') && ! $item['model'] instanceof Email) {
                $this->ask($run, $item, trim((string) ($verdict['reason'] ?? '')) ?: null);
                $asked++;
            }
        }

        return [$linked, $asked];
    }

    /**
     * Not sure: someone says, per name, whether it is. Until then it stays as
     * it is.
     *
     * @param  array{model: KnowledgeFact|DocumentVersion|Email, entity: Entity, text: string, as: string}  $item
     */
    private function ask(Run $run, array $item, ?string $reason): void
    {
        $mention = EntityMention::query()->firstOrCreate(
            ['run_id' => $run->id, 'normalized_mention' => EntityNames::normalize($item['as']), 'suggested_entity_id' => $item['entity']->id],
            [
                'mention' => Str::limit($item['as'], 150, ''),
                'entity_type_id' => $item['entity']->entity_type_id,
                'context' => Str::limit(EntityPrompt::mask($item['text']), 400),
                'suggestion' => MentionAnswer::Existing,
                'reason' => $reason === null ? null : EntityPrompt::mask($reason),
            ],
        );

        if (! $item['model'] instanceof Email) {
            $this->mentions->about($mention, $item['model']);
        }
    }
}
