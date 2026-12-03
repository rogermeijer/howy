<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\EntityStatus;
use App\Enums\TopicReview;
use App\Facades\Tenancy;
use App\Http\Controllers\Controller;
use App\Http\Resources\Knowledge\DocumentResource;
use App\Models\Document;
use App\Models\Entity;
use App\Models\EntityType;
use App\Models\KnowledgeTopic;
use App\Services\Knowledge\Entities\EntityAwareness;
use App\Services\Knowledge\Topics\TopicStats;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The knowledge base home: the top-level folders and what changed recently.
 */
class KnowledgeController extends Controller
{
    public function index(Request $request, TopicStats $stats): Response
    {
        $roots = KnowledgeTopic::query()->whereNull('parent_id')->orderBy('name')->get();
        $counts = $stats->sourceCounts($roots);

        $topics = $roots->map(fn (KnowledgeTopic $topic): array => [
            'id' => $topic->id,
            'name' => $topic->name,
            'isNew' => $topic->review_status === TopicReview::New,
            'updatedAt' => $topic->updated_at?->toIso8601String(),
            'sourcesCount' => $counts[$topic->id] ?? 0,
        ]);

        $recent = Document::query()
            ->listed()
            ->with(['currentVersion', 'latestVersion.currentRun.steps', 'uploadedBy'])
            ->latest('updated_at')
            ->limit(12)
            ->get();

        return Inertia::render('knowledge/index', [
            'topics' => $topics,
            'recent' => DocumentResource::collection($recent)->resolve(),
            'documentsCount' => Document::query()->listed()->count(),
            'entityTypes' => $this->entityTypes(),
            'newTopicsCount' => KnowledgeTopic::query()->where('review_status', TopicReview::New)->count(),
            'canManage' => $request->user()->isAdminOf(Tenancy::account()),
        ]);
    }

    /**
     * The clients, projects and so on, with those that changed last: while
     * they are kept track of, and as long as there are any.
     *
     * @return list<array<string, mixed>>
     */
    private function entityTypes(): array
    {
        return array_values(EntityType::query()
            ->withCount(['entities' => fn (Builder $query) => $query->where('status', EntityStatus::Active)])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->filter(fn (EntityType $type): bool => EntityAwareness::enabled() || $type->getAttribute('entities_count') > 0)
            ->map(fn (EntityType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'count' => (int) $type->getAttribute('entities_count'),
                'recent' => $type->entities()->where('status', EntityStatus::Active)->latest('updated_at')->limit(3)->get(['id', 'name'])->map(fn (Entity $entity): array => ['id' => $entity->id, 'name' => $entity->name])->all(),
            ])
            ->all());
    }
}
