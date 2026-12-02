<?php

namespace App\Services\Knowledge\Facts;

use App\Enums\FactStatus;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\EntityMentionTarget;
use App\Models\KnowledgeFact;
use App\Models\Statement;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\KnowledgeLanguage;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Writes statements taken from a text as facts sourced from it: a mail now,
 * whatever else tells Howy something later. Writing and embedding are apart,
 * so facts can be written inside a transaction and embedded after it.
 */
class FactWriter
{
    public function __construct(private readonly AiGateway $ai) {}

    /**
     * What a statement is about, its fact is about too.
     *
     * @param  list<Statement>  $statements
     * @param  string|null  $validFrom  from when, for a statement that does not say
     * @return list<KnowledgeFact> in the order given
     */
    public function write(Model $source, array $statements, FactStatus $status, ?string $validFrom = null): array
    {
        // Statements are written in the knowledge base's language, whatever the source's.
        $searchConfig = KnowledgeLanguage::searchConfiguration();

        return array_map(function (Statement $statement) use ($source, $status, $validFrom, $searchConfig): KnowledgeFact {
            $fact = KnowledgeFact::create([
                'source_type' => $source->getMorphClass(),
                'source_id' => $source->getKey(),
                'statement' => $statement->statement,
                'subject' => $statement->subject === null ? null : mb_substr($statement->subject, 0, 120),
                'status' => $status,
                'valid_from' => $statement->valid_from?->toDateString() ?? $validFrom,
                'content_hash' => self::hash($statement->statement),
                'search_config' => $searchConfig,
            ]);

            foreach ($statement->entityLinks as $link) {
                EntityLink::create(['knowledge_fact_id' => $fact->id, ...$link->only(['entity_id', 'origin', 'confidence', 'created_by_user_id'])]);
                Entity::query()->whereKey($link->entity_id)->update(['summary_stale' => true]);
            }

            foreach ($statement->mentionTargets as $target) {
                EntityMentionTarget::create(['entity_mention_id' => $target->entity_mention_id, 'knowledge_fact_id' => $fact->id]);
            }

            return $fact;
        }, $statements);
    }

    /**
     * The same normalisation as document facts, so a claim matches across both.
     */
    public static function hash(string $statement): string
    {
        return hash('sha256', mb_strtolower((string) preg_replace('/\s+/u', ' ', $statement)));
    }

    /**
     * Without embeddings a fact is still found by its words, so a provider
     * that is down or not configured never loses a fact.
     *
     * @param  list<KnowledgeFact>  $facts
     */
    public function embed(Model $source, array $facts): void
    {
        if ($facts === [] || ! $this->ai->enabled()) {
            return;
        }

        try {
            $vectors = $this->ai->embed(
                array_map(fn (KnowledgeFact $fact): string => trim(($fact->subject ? $fact->subject.': ' : '').$fact->statement), $facts),
                'embed',
                $source,
            );
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        foreach ($vectors as $index => $vector) {
            $facts[$index]->update(['embedding' => $vector, 'embedding_model' => config('knowledge.embeddings.model')]);
        }
    }
}
