<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\EntityIdentifierKind;
use App\Enums\EntityStatus;
use App\Enums\FactStatus;
use App\Facades\Tenancy;
use App\Jobs\Knowledge\EmbedEntities;
use App\Models\Colleague;
use App\Models\DocumentSection;
use App\Models\DocumentSource;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityIdentifier;
use App\Models\EntityLink;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Services\Knowledge\Ai\AiGateway;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Which of the thousands an account may have a text could be about: the few
 * the model gets to see. Domains, addresses and codes are compared here and
 * never leave the application. Names, other names, abbreviations, the thread
 * and what is known of them do the rest, so a text that does not name one is
 * found too.
 */
class EntityCandidates
{
    public function __construct(private readonly AiGateway $ai) {}

    /**
     * @param  string  $text  everything of it the model gets to see
     * @return list<EntityCandidate> the likeliest first
     */
    public function forMail(Email $email, string $text): array
    {
        return $this->find(
            $text,
            $this->addresses($email, $text),
            $this->ofThread($email),
            Str::limit(trim($email->subject."\n".($email->content_text ?? $email->body_text ?? $email->snippet)), 2000, ''),
            $email,
        );
    }

    /**
     * @return list<EntityCandidate>
     */
    public function forVersion(DocumentVersion $version): array
    {
        $sections = DocumentSection::query()->with('summary')->where('document_version_id', $version->id)->orderBy('ordinal')->get();
        $facts = KnowledgeFact::query()->where('document_version_id', $version->id)->orderBy('id')->limit(400)->pluck('statement');
        $mails = DocumentSource::query()->with('email')->where('document_version_id', $version->id)->get()->pluck('email')->filter();

        $text = implode("\n", [
            $version->document->title,
            $version->original_filename,
            $version->summary->text ?? '',
            $sections->map(fn (DocumentSection $section): string => $section->heading_path.' '.($section->summary->text ?? ''))->implode("\n"),
            $facts->implode("\n"),
        ]);

        $previous = $version->previous();
        $before = $previous === null ? [] : $previous->entityLinks()->pluck('entity_id')->all();

        return $this->find(
            $text,
            array_values(array_unique($mails->flatMap(fn (Email $email): array => $this->addresses($email, $email->content_text ?? ''))->all())),
            array_values(array_unique(array_map(intval(...), [...$before, ...$mails->flatMap(fn (Email $email): array => $this->ofThread($email))->all()]))),
            Str::limit($version->document->title."\n".($version->summary->text ?? ''), 2000, ''),
            $version,
        );
    }

    /**
     * What can be told without a model or an embedding, by entity id.
     *
     * @param  list<string>  $addresses
     * @return array<int, list<string>> how, per entity
     */
    public function localMatches(string $text, array $addresses = []): array
    {
        $found = [];

        foreach ($this->byIdentifier($text, $addresses) as $id => $unique) {
            $found[$id][] = 'identifier';
        }

        foreach ($this->byName($text) as $id => $ambiguous) {
            $found[$id][] = $ambiguous ? 'ambiguous' : 'name';
        }

        return $found;
    }

    /**
     * The entities whose domain, address or code is in the mail, and theirs
     * alone: who it is about without asking anyone.
     *
     * @return list<int>
     */
    public function certainFor(Email $email): array
    {
        return array_keys(array_filter($this->byIdentifier('', $this->addresses($email, ''))));
    }

    /**
     * @param  list<string>  $addresses
     * @param  list<int>  $thread
     * @return list<EntityCandidate>
     */
    private function find(string $text, array $addresses, array $thread, string $gist, Model $subject): array
    {
        /** @var array<int, list<array{string, float, bool}>> $matches */
        $matches = [];
        $add = function (int $id, string $how, float $score, bool $ambiguous = false) use (&$matches): void {
            $matches[$id][] = [$how, $score, $ambiguous];
        };

        foreach ($this->byIdentifier($text, $addresses) as $id => $unique) {
            $add($id, 'identifier', $unique ? 100 : 60);
        }

        foreach ($thread as $id) {
            $add($id, 'thread', 70);
        }

        foreach ($this->byName($text) as $id => $ambiguous) {
            $add($id, 'name', $ambiguous ? 40 : 60, $ambiguous);
        }

        foreach ($this->byAbbreviation($text) as $id) {
            $add($id, 'abbreviation', 20);
        }

        $vector = $this->embed($gist, $subject);

        if ($vector !== null) {
            foreach ($this->byKnowledge($vector) as $id => $similarity) {
                $add($id, 'knowledge', 30 + 10 * $similarity);
            }

            foreach ($this->bySimilarity($vector) as $id => $similarity) {
                $add($id, 'similar', 10 + 10 * $similarity);
            }
        }

        return $this->rank($matches, $vector);
    }

    /**
     * @param  array<int, list<array{string, float, bool}>>  $matches
     * @param  list<float>|null  $vector
     * @return list<EntityCandidate>
     */
    private function rank(array $matches, ?array $vector): array
    {
        $entities = Entity::query()
            ->with(['type', 'identifiers'])
            ->whereKey(array_keys($matches))
            ->whereHas('type', fn (Builder $type) => $type->where('is_enabled', true))
            ->get();

        $candidates = [];

        foreach ($entities as $entity) {
            $candidate = new EntityCandidate($entity);

            foreach ($matches[$entity->id] as [$how, $score, $ambiguous]) {
                // One that is put away counts only when it is meant by name.
                if ($entity->status === EntityStatus::Archived && ! in_array($how, ['identifier', 'name'], true)) {
                    continue;
                }

                $candidate->add($how, $score + (count($candidate->matched) * 5), $ambiguous);
            }

            if ($candidate->matched !== []) {
                $candidates[] = $candidate;
            }
        }

        $limit = (int) config('knowledge.entities.candidates_per_type');

        $kept = collect($candidates)
            ->sortBy([fn (EntityCandidate $a, EntityCandidate $b): int => $b->score <=> $a->score, fn (EntityCandidate $a, EntityCandidate $b): int => $a->entity->id <=> $b->entity->id])
            ->groupBy(fn (EntityCandidate $candidate): int => $candidate->entity->entity_type_id)
            ->flatMap(fn ($group) => $group->take($limit))
            ->sortByDesc(fn (EntityCandidate $candidate): float => $candidate->score)
            ->values();

        foreach ($kept as $candidate) {
            $candidate->facts = $this->factsOf($candidate->entity, $vector);
        }

        return array_values($kept->all());
    }

    /**
     * By domain, address or code; true when it is this one's alone.
     *
     * @param  list<string>  $addresses
     * @return array<int, bool>
     */
    private function byIdentifier(string $text, array $addresses): array
    {
        $values = [
            EntityIdentifierKind::EmailAddress->value => $addresses,
            EntityIdentifierKind::EmailDomain->value => array_values(array_unique(array_merge(...array_map(EntityNames::domainsOf(...), $addresses), ...[[]]))),
            EntityIdentifierKind::Code->value => EntityNames::codes($text),
        ];

        $rows = new Collection;

        foreach ($values as $kind => $wanted) {
            if ($wanted !== []) {
                $rows = $rows->concat(EntityIdentifier::query()->where('kind', $kind)->whereIn('normalized_value', $wanted)->get());
            }
        }

        $held = $rows->groupBy('normalized_value')->map(fn ($group): int => $group->pluck('entity_id')->unique()->count());
        $found = [];

        foreach ($rows as $row) {
            $found[$row->entity_id] = ($found[$row->entity_id] ?? false) || $held[$row->normalized_value] === 1;
        }

        return $found;
    }

    /**
     * By name or another name; true when that says too little by itself: a few
     * letters, or a name several have.
     *
     * @return array<int, bool>
     */
    private function byName(string $text): array
    {
        $rows = new Collection;

        foreach (array_chunk(EntityNames::ngrams(Str::limit($text, 60000, ''), (int) config('knowledge.entities.ngram_max_words')), 2000) as $names) {
            $rows = $rows->concat(EntityIdentifier::query()
                ->whereIn('kind', [EntityIdentifierKind::Name, EntityIdentifierKind::Alias])
                ->whereIn('normalized_value', $names)
                ->get());
        }

        $held = $rows->groupBy('normalized_value')->map(fn ($group): int => $group->pluck('entity_id')->unique()->count());
        $found = [];

        foreach ($rows as $row) {
            $short = mb_strlen($row->normalized_value) <= 3;

            // A few letters only as they are written, in capitals.
            if ($short && preg_match('/\b'.preg_quote(Str::upper($row->value), '/').'\b/u', $text) !== 1) {
                continue;
            }

            $ambiguous = $short || $held[$row->normalized_value] > 1;
            $found[$row->entity_id] = ($found[$row->entity_id] ?? true) && $ambiguous;
        }

        return $found;
    }

    /**
     * @return list<int>
     */
    private function byAbbreviation(string $text): array
    {
        $abbreviations = EntityNames::abbreviations($text);

        if ($abbreviations === []) {
            return [];
        }

        return array_values(Entity::query()
            ->where('status', EntityStatus::Active)
            ->whereHas('type', fn (Builder $type) => $type->where('is_enabled', true))
            ->get(['id', 'name'])
            ->filter(fn (Entity $entity): bool => array_any($abbreviations, fn (string $abbreviation): bool => EntityNames::shortens($abbreviation, $entity->name)))
            ->map(fn (Entity $entity): int => $entity->id)
            ->all());
    }

    /**
     * Those the facts most like it are about: what it says gives away who.
     *
     * @param  list<float>  $vector
     * @return array<int, float>
     */
    private function byKnowledge(array $vector): array
    {
        return $this->scanning(function () use ($vector): array {
            $found = [];

            $facts = KnowledgeFact::query()
                ->with('entityLinks')
                ->whereHas('entityLinks')
                ->whereIn('status', [FactStatus::Core, FactStatus::Supplementary])
                ->whereNotNull('embedding')
                ->select('knowledge_facts.*')
                ->selectRaw('1 - (knowledge_facts.embedding <=> ?::vector) as similarity', [$this->literal($vector)])
                ->orderByRaw('knowledge_facts.embedding <=> ?::vector', [$this->literal($vector)])
                ->limit(10)
                ->get();

            foreach ($facts as $fact) {
                $similarity = (float) $fact->getAttribute('similarity');

                if ($similarity < (float) config('knowledge.entities.candidate_min_similarity')) {
                    continue;
                }

                foreach ($fact->entityLinks as $link) {
                    $found[$link->entity_id] = max($found[$link->entity_id] ?? 0, $similarity);
                }
            }

            return $found;
        });
    }

    /**
     * Those whose own words are most like it, for what is spelled differently.
     *
     * @param  list<float>  $vector
     * @return array<int, float>
     */
    private function bySimilarity(array $vector): array
    {
        return $this->scanning(fn (): array => Entity::query()
            ->where('status', EntityStatus::Active)
            ->whereNotNull('embedding')
            ->select('entities.id')
            ->selectRaw('1 - (entities.embedding <=> ?::vector) as similarity', [$this->literal($vector)])
            ->orderByRaw('entities.embedding <=> ?::vector', [$this->literal($vector)])
            ->limit((int) config('knowledge.entities.candidates_per_type'))
            ->get()
            ->filter(fn (Entity $entity): bool => (float) $entity->getAttribute('similarity') >= (float) config('knowledge.entities.candidate_min_similarity'))
            ->mapWithKeys(fn (Entity $entity): array => [$entity->id => (float) $entity->getAttribute('similarity')])
            ->all());
    }

    /**
     * @param  list<float>|null  $vector
     * @return list<string>
     */
    private function factsOf(Entity $entity, ?array $vector): array
    {
        return array_values(KnowledgeFact::query()
            ->inScope([$entity->id])
            ->whereIn('status', [FactStatus::Core, FactStatus::Supplementary])
            ->when(
                $vector !== null,
                // Over its own facts alone, so exactly, not along the index;
                // one without an embedding comes last.
                fn (Builder $query) => $query->orderByRaw('(knowledge_facts.embedding <=> ?::vector) + 0', [$this->literal($vector ?? [])]),
                fn (Builder $query) => $query->latest('id'),
            )
            ->limit((int) config('knowledge.entities.candidate_facts'))
            ->pluck('statement')
            ->all());
    }

    /**
     * Who is on the mail and quoted in it, besides ourselves.
     *
     * @return list<string>
     */
    private function addresses(Email $email, string $text): array
    {
        preg_match_all('/[^\s<>@"\']+@[^\s<>@"\']+\.[a-z]{2,}/i', $text, $inText);

        $addresses = array_map(fn (string $address): string => Str::lower(trim($address, '.,;:()<>')), array_filter([
            $email->from_email,
            ...array_column($email->to ?? [], 'email'),
            ...array_column($email->cc ?? [], 'email'),
            ...array_column($email->quotes ?? [], 'email'),
            ...$inText[0],
        ]));

        $own = Mailbox::query()->pluck('email_address')->map(fn (string $address): string => Str::lower($address));
        $colleagues = Colleague::query()->whereIn('email', $addresses)->pluck('email')->map(fn (string $address): string => Str::lower($address));
        $domain = Str::lower((string) Tenancy::account()->domain);

        return array_values(array_unique(array_filter($addresses, fn (string $address): bool => ! $own->contains($address)
            && ! $colleagues->contains($address)
            && ($domain === '' || Str::after($address, '@') !== $domain))));
    }

    /**
     * What the other mails of the thread are about.
     *
     * @return list<int>
     */
    private function ofThread(Email $email): array
    {
        if ($email->provider_thread_id === null) {
            return [];
        }

        return array_values(array_unique(array_map(intval(...), EntityLink::query()
            ->whereIn('email_id', Email::query()->where('mailbox_id', $email->mailbox_id)->where('provider_thread_id', $email->provider_thread_id)->select('id'))
            ->pluck('entity_id')
            ->all())));
    }

    /**
     * @return list<float>|null
     */
    private function embed(string $gist, Model $subject): ?array
    {
        // Nothing to compare it with: no call.
        if (trim($gist) === '' || ! $this->ai->enabled() || Entity::query()->doesntExist()) {
            return null;
        }

        if (Entity::query()->whereNull('embedding')->exists()) {
            EmbedEntities::dispatchOnCommit();
        }

        try {
            return $this->ai->embed([$gist], 'entity_match', $subject)[0];
        } catch (Throwable $e) {
            // Names and identifiers still say who it can be.
            report($e);

            return null;
        }
    }

    /**
     * Along the index, but far enough to pass the filters.
     *
     * @template T
     *
     * @param  callable(): T  $query
     * @return T
     */
    private function scanning(callable $query): mixed
    {
        return DB::transaction(function () use ($query): mixed {
            DB::statement("SET LOCAL hnsw.iterative_scan = 'relaxed_order'");
            DB::statement('SET LOCAL hnsw.ef_search = 100');

            return $query();
        });
    }

    /**
     * @param  list<float>  $vector
     */
    private function literal(array $vector): string
    {
        return '['.implode(',', $vector).']';
    }
}
