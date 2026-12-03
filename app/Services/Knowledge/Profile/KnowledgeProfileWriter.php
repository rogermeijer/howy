<?php

namespace App\Services\Knowledge\Profile;

use App\Enums\FactStatus;
use App\Enums\KnowledgeOrigin;
use App\Jobs\Knowledge\RefreshKnowledgeProfile;
use App\Models\Document;
use App\Models\EntityType;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeProfile;
use App\Models\KnowledgeTopic;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\KnowledgeProfiler;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Entities\EntityAwareness;
use App\Services\Knowledge\KnowledgeLanguage;
use Illuminate\Support\Str;

/**
 * Keeps the description of what the account's knowledge base is about.
 *
 * Left to Howy it follows what was approved: never what still waits, so a
 * document that does not belong cannot shift what it is judged by. Once an
 * administrator wrote it, it is theirs until they hand it back.
 */
class KnowledgeProfileWriter
{
    public function __construct(private readonly AiGateway $ai) {}

    public function current(): ?KnowledgeProfile
    {
        return KnowledgeProfile::query()->first();
    }

    /**
     * What it is about, or null when there is nothing to say yet.
     */
    public function text(): ?string
    {
        return $this->current()?->text;
    }

    /**
     * Write it from what is approved now, unless that is what it was written
     * from or a person wrote it.
     *
     * @return bool whether it says something else now
     */
    public function refresh(): bool
    {
        $profile = KnowledgeProfile::query()->createOrFirst([], ['origin' => KnowledgeOrigin::Ai]);

        if ($profile->isManual()) {
            return false;
        }

        $material = $this->material((int) config('knowledge.fit.material_max_chars'));
        $hash = hash('sha256', KnowledgeLanguage::instruction()."\n".$material);

        if ($profile->input_hash === $hash) {
            return false;
        }

        $text = null;

        if ($material !== '') {
            if (! $this->ai->enabled()) {
                return false;
            }

            $text = Str::limit(trim((string) ($this->ai->structured(
                new KnowledgeProfiler,
                KnowledgeLanguage::instruction()."\n\n".($profile->text === null || $profile->input_hash === null ? '' : "<current>\n{$profile->text}\n</current>\n\n").$material,
                'knowledge_profile',
                $profile,
            )['description'] ?? '')), (int) config('knowledge.fit.profile_max_chars'), '…');

            if ($text === '') {
                return false;
            }
        }

        // Not over what a person wrote in the meantime.
        $written = KnowledgeProfile::query()->whereKey($profile->id)->where('origin', KnowledgeOrigin::Ai)->update([
            'text' => $text,
            'input_hash' => $hash,
            'model' => $text === null ? null : $this->ai->modelFor('knowledge_profile'),
            'written_at' => $text === null ? null : now(),
            'edited_by_user_id' => null,
        ]);

        return $written > 0 && $text !== $profile->text;
    }

    /**
     * An administrator writes it themselves.
     */
    public function write(string $text, User $by): void
    {
        KnowledgeProfile::query()->updateOrCreate([], [
            'text' => $text,
            'origin' => KnowledgeOrigin::Manual,
            'input_hash' => null,
            'model' => null,
            'edited_by_user_id' => $by->id,
            'written_at' => now(),
        ]);

        RefreshKnowledgeProfile::dispatchOnCommit(judgeAgain: true);
    }

    /**
     * Back to Howy. What was written stays until Howy wrote it anew, from
     * scratch: the administrator's words are not carried on.
     */
    public function handBack(): void
    {
        KnowledgeProfile::query()->where('origin', KnowledgeOrigin::Manual)->update([
            'origin' => KnowledgeOrigin::Ai,
            'input_hash' => null,
        ]);

        RefreshKnowledgeProfile::dispatchOnCommit(judgeAgain: true);
    }

    /**
     * The knowledge base at a glance, from what is approved alone and about
     * the whole organisation: its clients do not shift what it is about. That
     * it keeps track of them does belong to it.
     *
     * @param  Document|null  $except  a document to leave out
     */
    public function material(int $maxChars, ?Document $except = null): string
    {
        $topics = KnowledgeTopic::query()
            ->whereNull('parent_id')
            ->whereNotNull('summary')
            ->orderBy('path')
            ->get()
            ->map(fn (KnowledgeTopic $topic): string => "- {$topic->name}: {$topic->summary}");

        $documents = Document::query()
            ->whereNotNull('current_version_id')
            ->whereNull('ignored_at')
            ->whereDoesntHave('currentVersion.entityLinks')
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except?->id))
            ->with('currentVersion.summary')
            ->orderByDesc('is_core')
            ->orderBy('id')
            ->get()
            ->map(fn (Document $document): string => "- {$document->title} ({$document->type->value}): ".($document->currentVersion->summary->text ?? '–'));

        $facts = KnowledgeFact::query()
            ->inScope([])
            ->where('source_type', 'email')
            ->whereIn('status', FactStatus::live())
            ->latest('id')
            ->limit(50)
            ->pluck('statement')
            ->map(fn (string $statement): string => "- {$statement}");

        if ($documents->isEmpty() && $facts->isEmpty()) {
            return '';
        }

        // Each part keeps its share, so a long one never pushes out the rest.
        $parts = array_filter([
            'folders' => Str::limit($topics->implode("\n"), intdiv($maxChars, 3), '…'),
            'documents' => Str::limit($documents->implode("\n"), intdiv($maxChars, 2), '…'),
            'facts' => Str::limit($facts->implode("\n"), intdiv($maxChars, 6), '…'),
            'kept_track_of' => $this->kinds(),
        ], fn (string $part): bool => $part !== '');

        return implode("\n\n", array_map(fn (string $part, string $tag): string => "<{$tag}>\n{$part}\n</{$tag}>", $parts, array_keys($parts)));
    }

    /**
     * The kinds of things it keeps track of, while it does.
     */
    private function kinds(): string
    {
        return EntityAwareness::enabled()
            ? EntityType::query()->where('is_enabled', true)->orderBy('sort_order')->orderBy('name')->pluck('name')->implode(', ')
            : '';
    }
}
