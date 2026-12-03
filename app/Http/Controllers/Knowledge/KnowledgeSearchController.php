<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\DocumentType;
use App\Facades\Tenancy;
use App\Http\Controllers\Controller;
use App\Models\Entity;
use App\Services\Knowledge\Search\FactHit;
use App\Services\Knowledge\Search\KnowledgeSearch;
use App\Services\Knowledge\Search\Passage;
use App\Services\Knowledge\Search\SearchQuery;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Search the knowledge base the way an answer would be built from it:
 * passages with their exact source, plus the facts that match.
 */
class KnowledgeSearchController extends Controller
{
    public function index(Request $request, KnowledgeSearch $search): Response
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:500'],
            'type' => ['nullable', Rule::enum(DocumentType::class)],
            'topic' => ['nullable', 'integer'],
            // The whole organisation, or one of what the account keeps track of.
            'about' => ['nullable', 'string', 'regex:/^(company|\d{1,18})$/'],
        ]);

        $text = trim((string) ($validated['q'] ?? ''));
        $type = isset($validated['type']) ? DocumentType::from($validated['type']) : null;

        $about = $validated['about'] ?? null;
        $entity = $about === null || $about === 'company' ? null : Entity::query()->with('type')->findOrFail((int) $about);

        $result = $text === '' ? null : $search->search(new SearchQuery(
            text: $text,
            documentTypes: $type ? [$type] : [],
            topicId: isset($validated['topic']) ? (int) $validated['topic'] : null,
            entityIds: match (true) {
                $entity !== null => [$entity->id],
                $about === 'company' => [],
                default => null,
            },
        ));

        return Inertia::render('knowledge/search', [
            'query' => [
                'q' => $text,
                'type' => $type?->value,
                'company' => $about === 'company',
                'about' => $entity === null ? null : ['id' => $entity->id, 'name' => $entity->name, 'type' => $entity->type->name],
            ],
            'canScope' => Entity::query()->exists(),
            'types' => array_map(fn (DocumentType $item): array => ['value' => $item->value, 'label' => __($item->label())], DocumentType::cases()),
            'result' => $result === null ? null : [
                'tokenCount' => $result->tokenCount,
                'usedVectors' => $result->usedVectors,
                'passages' => array_map(fn (Passage $passage): array => [
                    'documentId' => $passage->documentId,
                    'versionId' => $passage->versionId,
                    'versionNumber' => $passage->versionNumber,
                    'documentTitle' => $passage->documentTitle,
                    'sectionId' => $passage->sectionId,
                    'headingPath' => $passage->headingPath,
                    'pageFrom' => $passage->pageFrom,
                    'pageTo' => $passage->pageTo,
                    'text' => $passage->text,
                    'score' => round($passage->score, 4),
                    'tokenCount' => $passage->tokenCount,
                    'ranks' => $passage->ranks,
                    'wholeSection' => $passage->wholeSection,
                    'about' => $this->about($passage->entities),
                ], $this->ownFirst($result->passages, $entity)),
                'facts' => array_map(fn (FactHit $fact): array => [
                    'id' => $fact->id,
                    'statement' => $fact->statement,
                    'status' => $fact->status->value,
                    'validFrom' => $fact->validFrom,
                    'documentId' => $fact->documentId,
                    'documentTitle' => $fact->documentTitle,
                    'sectionId' => $fact->sectionId,
                    'headingPath' => $fact->headingPath,
                    'pageFrom' => $fact->pageFrom,
                    'emailId' => $fact->emailId,
                    'emailSubject' => $fact->emailSubject,
                    'sourcesCount' => $fact->sourcesCount,
                    'sourceRemoved' => $fact->sourceRemoved,
                    'about' => $this->about($fact->entities),
                ], $this->ownFirst($result->facts, $entity)),
            ],
            'canDebug' => $request->user()->isAdminOf(Tenancy::account()),
        ]);
    }

    /**
     * What is about it goes before what holds for the whole organisation.
     *
     * @template THit of FactHit|Passage
     *
     * @param  list<THit>  $hits
     * @return list<THit>
     */
    private function ownFirst(array $hits, ?Entity $entity): array
    {
        if ($entity === null) {
            return $hits;
        }

        [$own, $general] = collect($hits)->partition(fn (FactHit|Passage $hit): bool => isset($hit->entities[$entity->id]));

        return [...array_values($own->all()), ...array_values($general->all())];
    }

    /**
     * @param  array<int, string>  $entities
     * @return list<array{id: int, name: string}>
     */
    private function about(array $entities): array
    {
        return array_map(fn (int $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($entities), $entities);
    }
}
