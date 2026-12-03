<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\EntityIdentifierKind;
use App\Enums\EntityOrigin;
use App\Enums\EntityStatus;
use App\Enums\FactStatus;
use App\Enums\RunKind;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\StatementVerdict;
use App\Facades\Tenancy;
use App\Http\Controllers\Controller;
use App\Http\Requests\Knowledge\StoreEntityRequest;
use App\Http\Requests\Knowledge\UpdateEntityRequest;
use App\Models\Entity;
use App\Models\EntityExternalRef;
use App\Models\EntityIdentifier;
use App\Models\EntityLink;
use App\Models\EntityRelation;
use App\Models\EntityRelationType;
use App\Models\EntityType;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\Statement;
use App\Services\Knowledge\Entities\EntityAwareness;
use App\Services\Knowledge\Entities\EntityCatalog;
use App\Services\Knowledge\Entities\EntityNames;
use App\Services\Knowledge\Entities\EntityRelations;
use App\Services\Knowledge\Facts\FactSourcePresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Clients, projects and whatever else the account keeps track of: everyone
 * reads them, administrators curate them.
 *
 * Typed bindings, so another account's entity 404s through the tenant scope.
 */
class EntityController extends Controller
{
    public function __construct(
        private readonly EntityCatalog $catalog,
        private readonly FactSourcePresenter $sources,
        private readonly EntityRelations $relations,
    ) {}

    public function index(Request $request): Response
    {
        $types = EntityType::query()
            ->withCount(['entities' => fn (Builder $query) => $query->where('status', EntityStatus::Active)])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $type = $types->firstWhere('id', $request->integer('type')) ?? $types->first();
        $archived = $request->boolean('archived');
        $q = trim((string) $request->string('q'));

        $entities = Entity::query()
            ->with(['identifiers' => fn ($query) => $query->where('kind', EntityIdentifierKind::Alias), 'relations.type', 'relations.to'])
            ->withCount([
                'links as facts_count' => fn (Builder $query) => $query->whereHas('fact', fn (Builder $query) => $query->whereIn('status', FactStatus::live())),
                'links as documents_count' => fn (Builder $query) => $query->whereHas('documentVersion.document', $this->published(...)),
            ])
            ->where('entity_type_id', $type->id ?? 0)
            ->where('status', $archived ? EntityStatus::Archived : EntityStatus::Active)
            ->when($q !== '', fn (Builder $query) => $this->matching($query, $q))
            ->orderBy('name')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (Entity $entity): array => [
                'id' => $entity->id,
                'name' => $entity->name,
                'description' => $entity->description,
                'aliases' => $entity->identifiers->pluck('value')->all(),
                'relations' => $entity->relations->map(fn (EntityRelation $relation): string => $relation->type->name.' '.$relation->to->name)->all(),
                'factsCount' => (int) $entity->getAttribute('facts_count'),
                'documentsCount' => (int) $entity->getAttribute('documents_count'),
                'updatedAt' => $entity->updated_at?->toIso8601String(),
            ]);

        return Inertia::render('knowledge/entities/index', [
            'types' => $types->map(fn (EntityType $item): array => ['id' => $item->id, 'name' => $item->name, 'count' => (int) $item->getAttribute('entities_count')])->values(),
            'typeId' => $type?->id,
            'entities' => $entities,
            'q' => $q,
            'archived' => $archived,
            'enabled' => EntityAwareness::enabled(),
            'find' => $type === null ? null : $this->find(fn (Builder $query) => $query->where('entity_type_id', $type->id)),
            'canManage' => $request->user()->isAdminOf(Tenancy::account()),
        ]);
    }

    public function show(Request $request, Entity $entity): Response
    {
        $entity->load(['type', 'identifiers.createdBy', 'externalRefs', 'relations.type', 'relations.to.type', 'inverseRelations.type', 'inverseRelations.from.type']);

        // What shares its knowledge with it: an answer about it uses that too.
        $sharing = Entity::query()->whereKey($this->relations->sharing([$entity->id]))->orderBy('name')->get(['id', 'name']);
        $related = $request->boolean('related') && $sharing->isNotEmpty();

        $page = KnowledgeFact::query()
            ->with(['sources.version', 'sources.section', 'entityLinks.entity.type', 'relatedFact'])
            ->inScope([$entity->id, ...($related ? array_map(intval(...), $sharing->modelKeys()) : [])])
            ->whereIn('status', FactStatus::live())
            ->orderByDesc('id')
            ->paginate(50, pageName: 'facts')
            ->withQueryString();

        $rules = $this->rules($page->getCollection());

        $facts = $page->through(fn (KnowledgeFact $fact): array => [
            'id' => $fact->id,
            'statement' => $fact->statement,
            'sources' => $this->sources->present($fact),
            // What else it is about.
            'also' => $fact->entityLinks->where('entity_id', '!=', $entity->id)->map(fn (EntityLink $link): array => ['id' => $link->entity_id, 'name' => $link->entity->name])->values()->all(),
            'linkId' => $fact->entityLinks->firstWhere('entity_id', $entity->id)?->id,
            // The rule of the whole organisation it is an exception to.
            'rule' => $rules[$fact->id] ?? null,
        ]);

        $links = EntityLink::query()
            ->with(['documentVersion.document', 'email', 'topic'])
            ->where('entity_id', $entity->id)
            ->whereNull('knowledge_fact_id')
            ->whereNull('statement_id')
            // Of a document, what its published version is about.
            ->where(fn (Builder $query) => $query->whereNull('document_version_id')->orWhereHas('documentVersion.document', $this->published(...)))
            ->orderByDesc('id')
            ->get();

        return Inertia::render('knowledge/entities/show', [
            'entity' => [
                'id' => $entity->id,
                'name' => $entity->name,
                'description' => $entity->description,
                'summary' => $entity->summary,
                'archived' => $entity->status === EntityStatus::Archived,
                'type' => ['id' => $entity->type->id, 'name' => $entity->type->name],
                'createdAt' => $entity->created_at?->toIso8601String(),
            ],
            'identifiers' => $entity->identifiers->where('kind', '!=', EntityIdentifierKind::Name)->map(fn (EntityIdentifier $identifier): array => [
                'id' => $identifier->id,
                'kind' => $identifier->kind->value,
                'kindLabel' => $identifier->kind->label(),
                'value' => $identifier->value,
                'addedBy' => $identifier->createdBy?->name,
            ])->values(),
            'identifierKinds' => array_values(array_map(
                fn (EntityIdentifierKind $kind): array => ['value' => $kind->value, 'label' => $kind->label()],
                array_filter(EntityIdentifierKind::cases(), fn (EntityIdentifierKind $kind): bool => $kind !== EntityIdentifierKind::Name),
            )),
            'externalRefs' => $entity->externalRefs->map(fn (EntityExternalRef $ref): array => ['id' => $ref->id, 'provider' => $ref->provider, 'externalId' => $ref->external_id, 'url' => $ref->url])->values(),
            'relations' => [
                ...$entity->relations->map(fn (EntityRelation $relation): array => $this->relation($relation, $relation->type->name, $relation->to))->all(),
                ...$entity->inverseRelations->map(fn (EntityRelation $relation): array => $this->relation($relation, $relation->type->inverse_name ?? $relation->type->name, $relation->from))->all(),
            ],
            'relationOptions' => $this->relationOptions($entity),
            'facts' => $facts,
            'sharing' => $sharing->map(fn (Entity $other): array => ['id' => $other->id, 'name' => $other->name])->values(),
            'related' => $related,
            'find' => $this->find(fn (Builder $query) => $query->where('entity_id', $entity->id)),
            'documents' => $links->whereNotNull('document_version_id')->map(fn (EntityLink $link): array => [
                'linkId' => $link->id,
                'id' => $link->documentVersion?->document_id,
                'title' => $link->documentVersion?->document->title,
                'ignored' => $link->documentVersion?->document->isIgnored() ?? false,
                // Its facts about this one, which go along when that changes.
                'facts' => KnowledgeFact::query()
                    ->where('document_id', $link->documentVersion?->document_id)
                    ->whereIn('status', FactStatus::live())
                    ->whereHas('entityLinks', fn (Builder $query) => $query->where('entity_id', $entity->id))
                    ->count(),
            ])->values(),
            'threads' => $links->whereNotNull('email_id')->unique(fn (EntityLink $link): string => $link->email?->mailbox_id.':'.$link->email?->provider_thread_id)->map(fn (EntityLink $link): array => [
                'linkId' => $link->id,
                'id' => $link->email_id,
                'subject' => $link->email?->subject,
                'from' => $link->email?->senderName(),
                'receivedAt' => $link->email?->received_at?->toIso8601String(),
            ])->values(),
            'folders' => $links->whereNotNull('knowledge_topic_id')->map(fn (EntityLink $link): array => [
                'linkId' => $link->id,
                'id' => $link->knowledge_topic_id,
                'name' => $link->topic?->name,
            ])->values(),
            'canManage' => $request->user()->isAdminOf(Tenancy::account()),
        ]);
    }

    /**
     * For the picker: what matches, of every type or one.
     */
    public function lookup(Request $request): JsonResponse
    {
        $q = trim((string) $request->string('q'));

        $entities = Entity::query()
            ->with(['type', 'identifiers' => fn ($query) => $query->where('kind', EntityIdentifierKind::Alias)])
            ->when($request->filled('type'), fn (Builder $query) => $query->where('entity_type_id', $request->integer('type')))
            ->when($request->filled('except'), fn (Builder $query) => $query->whereKeyNot($request->integer('except')))
            ->when($q !== '', fn (Builder $query) => $this->matching($query, $q), fn (Builder $query) => $query->where('status', EntityStatus::Active)->latest('updated_at'))
            ->orderBy('status')
            ->orderBy('name')
            ->limit((int) config('knowledge.entities.lookup_limit'))
            ->get();

        return response()->json($entities->map(fn (Entity $entity): array => [
            'id' => $entity->id,
            'name' => $entity->name,
            'typeId' => $entity->entity_type_id,
            'type' => $entity->type->name,
            'aliases' => $entity->identifiers->pluck('value')->all(),
            'archived' => $entity->status === EntityStatus::Archived,
        ])->values());
    }

    public function store(StoreEntityRequest $request): RedirectResponse
    {
        $type = EntityType::query()->findOrFail($request->integer('entity_type_id'));

        $entity = $this->catalog->create(
            $type,
            $request->validated('name'),
            $request->validated('description'),
            array_values($request->validated('aliases', [])),
            EntityOrigin::Manual,
            $request->user(),
        );

        return to_route('knowledge.entities.show', $entity);
    }

    public function update(UpdateEntityRequest $request, Entity $entity): RedirectResponse
    {
        $this->catalog->update($entity, $request->validated('name'), $request->validated('description'));

        return back();
    }

    public function archive(Entity $entity): RedirectResponse
    {
        $this->catalog->archive($entity);

        return back();
    }

    public function restore(Entity $entity): RedirectResponse
    {
        $this->catalog->restore($entity);

        return back();
    }

    /**
     * Two that turn out to be one: this one goes into the other.
     */
    public function merge(Request $request, Entity $entity): RedirectResponse
    {
        $request->validate(['target_id' => ['required', 'integer']]);
        $target = Entity::query()->findOrFail($request->integer('target_id'));

        if ($target->id === $entity->id || $target->entity_type_id !== $entity->entity_type_id) {
            throw ValidationException::withMessages(['target_id' => __('Choose another one of the same kind.')]);
        }

        $this->catalog->merge($entity, $target, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __(':source is merged into :target.', ['source' => $entity->name, 'target' => $target->name])]);

        return to_route('knowledge.entities.show', $target);
    }

    /**
     * By name, another name, a domain, an address or a code.
     *
     * @param  Builder<Entity>  $query
     */
    private function matching(Builder $query, string $q): void
    {
        $like = '%'.addcslashes(EntityNames::normalize($q), '%_\\').'%';
        $raw = '%'.addcslashes(mb_strtolower($q), '%_\\').'%';

        $query->where(fn (Builder $query) => $query
            ->where('normalized_name', 'like', $like)
            ->orWhereHas('identifiers', fn (Builder $query) => $query
                ->where('normalized_value', 'like', $like)
                ->orWhereRaw('lower(value) like ?', [$raw])));
    }

    /**
     * @param  Builder<covariant Model>  $query  a document, reached from a link to one of its versions
     */
    private function published(Builder $query): void
    {
        $query->whereColumn('documents.current_version_id', 'entity_links.document_version_id');
    }

    /**
     * What facts are exceptions to, as found when they were held against it
     * and as long as it holds.
     *
     * @param  Collection<int, KnowledgeFact>  $facts
     * @return array<int, string> by fact id
     */
    private function rules(Collection $facts): array
    {
        $live = fn (?KnowledgeFact $rule): bool => in_array($rule?->status, FactStatus::live(), true);
        $rules = [];

        foreach ($facts->where('review_verdict', 'exception') as $fact) {
            if ($live($fact->relatedFact)) {
                $rules[$fact->id] = (string) $fact->relatedFact?->statement;
            }
        }

        $statements = Statement::query()
            ->with('existingFact')
            ->whereIn('fact_id', $facts->pluck('id'))
            ->where('verdict', StatementVerdict::Exception)
            ->get();

        foreach ($statements as $statement) {
            if ($live($statement->existingFact)) {
                $rules[(int) $statement->fact_id] = (string) $statement->existingFact?->statement;
            }
        }

        return $rules;
    }

    /**
     * The last time Howy looked for what is known already, if it did.
     *
     * @param  callable(Builder<Run>): mixed  $on
     * @return array<string, mixed>|null
     */
    private function find(callable $on): ?array
    {
        $run = Run::query()->current()->with('steps')->where('kind', RunKind::Link)->where($on(...))->latest('id')->first();

        if ($run === null) {
            return null;
        }

        $meta = $run->steps->firstWhere('step', RunStepType::Link)->meta ?? [];

        return [
            'runId' => $run->id,
            'active' => $run->status->isActive(),
            'failed' => $run->status === RunStatus::Failed,
            'waits' => $run->waitingStep(RunStepType::ConfirmEntities) !== null,
            'looked' => (int) ($meta['looked'] ?? 0),
            'linked' => EntityLink::query()->where('run_id', $run->id)->count(),
            'at' => $run->created_at?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function relation(EntityRelation $relation, string $label, Entity $other): array
    {
        return [
            'id' => $relation->id,
            'label' => $label,
            'sharesKnowledge' => $relation->type->shares_knowledge,
            'entity' => ['id' => $other->id, 'name' => $other->name, 'type' => $other->type->name],
        ];
    }

    /**
     * How this one can relate to others, read from its side.
     *
     * @return list<array{id: int, label: string, inverse: bool, typeId: int|null, sharesKnowledge: bool}>
     */
    private function relationOptions(Entity $entity): array
    {
        $options = [];

        foreach (EntityRelationType::query()->orderBy('name')->get() as $type) {
            if ($type->from_entity_type_id === null || $type->from_entity_type_id === $entity->entity_type_id) {
                $options[] = ['id' => $type->id, 'label' => $type->name, 'inverse' => false, 'typeId' => $type->to_entity_type_id, 'sharesKnowledge' => $type->shares_knowledge];
            }

            // Without an inverse it reads the same from both sides.
            if ($type->inverse_name !== null && ($type->to_entity_type_id === null || $type->to_entity_type_id === $entity->entity_type_id)) {
                $options[] = ['id' => $type->id, 'label' => $type->inverse_name, 'inverse' => true, 'typeId' => $type->from_entity_type_id, 'sharesKnowledge' => $type->shares_knowledge];
            }
        }

        return $options;
    }
}
