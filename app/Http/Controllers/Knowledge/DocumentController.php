<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\DocumentFormat;
use App\Enums\DocumentType;
use App\Enums\RunTrigger;
use App\Facades\Tenancy;
use App\Http\Controllers\Controller;
use App\Http\Requests\Knowledge\DestroyDocumentRequest;
use App\Http\Requests\Knowledge\StoreDocumentRequest;
use App\Http\Requests\Knowledge\UpdateDocumentRequest;
use App\Http\Resources\Knowledge\DocumentResource;
use App\Models\Document;
use App\Services\Knowledge\DocumentUploader;
use App\Services\Knowledge\Facts\FactSources;
use App\Services\Runs\DocumentRuns;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Uploaded documents: list, upload, edit and remove. Uploading only stores the
 * file; processing runs on the queue and the list polls for its progress.
 */
class DocumentController extends Controller
{
    public function index(Request $request): Response
    {
        $documents = Document::query()
            ->listed()
            ->with(['currentVersion', 'latestVersion.currentRun.steps', 'uploadedBy'])
            ->orderBy('title')
            ->get();

        return Inertia::render('knowledge/documents/index', [
            'documents' => DocumentResource::collection($documents)->resolve(),
            'types' => array_map(fn (DocumentType $type): array => [
                'value' => $type->value,
                'label' => __($type->label()),
            ], DocumentType::cases()),
            'defaultLanguage' => Tenancy::account()->locale->value,
            'filter' => in_array($request->query('filter'), ['review', 'ignored'], true) ? $request->query('filter') : null,
            'maxUploadMegabytes' => (int) round((int) config('knowledge.upload.max_kilobytes') / 1024),
            'uploadAccept' => implode(',', [
                ...array_map(fn (string $extension): string => ".{$extension}", DocumentFormat::allExtensions()),
                ...DocumentFormat::allMimeTypes(),
            ]),
            'canManage' => $canManage = $request->user()->isAdminOf(Tenancy::account()),
            // ?upload=1 opens the upload dialog, so setup can link straight to it.
            'openUpload' => $canManage && $request->query('upload') === '1',
        ]);
    }

    public function store(StoreDocumentRequest $request, DocumentUploader $uploader): RedirectResponse
    {
        /** @var array{title?: string|null, type: string, is_core: bool, language: string, effective_date?: string|null} $attributes */
        $attributes = $request->safe()->except('file');

        $document = $uploader->create($request->file('file'), $attributes, $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => __(':title is uploaded and being processed. It is searched once you approve it.', ['title' => $document->title]),
        ]);

        return to_route('knowledge.documents.index');
    }

    public function update(UpdateDocumentRequest $request, Document $document): RedirectResponse
    {
        $document->update($request->validated());

        return back();
    }

    /**
     * What removing a document would do to its facts, for the remover to
     * choose: how many are stated only here, and how many elsewhere too.
     */
    public function removal(Document $document, FactSources $facts): JsonResponse
    {
        return response()->json($facts->impact($document));
    }

    public function destroy(DestroyDocumentRequest $request, Document $document, DocumentUploader $uploader): RedirectResponse
    {
        $result = $uploader->delete($document, $request->keepsFacts());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $request->keepsFacts() && $result['kept'] > 0
                ? __(':title is removed; its :count facts stay in the knowledge base.', ['title' => $document->title, 'count' => $result['kept']])
                : __(':title is removed from the knowledge base.', ['title' => $document->title]),
        ]);

        return to_route('knowledge.documents.index');
    }

    /**
     * Run the pipeline again for the newest version, e.g. after a failure:
     * what reads the same keeps its summary and facts. Asked to interpret it
     * again, everything is read anew and replaces what was there.
     */
    public function reprocess(Request $request, Document $document, DocumentRuns $runs): RedirectResponse
    {
        $afresh = $request->boolean('afresh');

        if ($document->latestVersion !== null) {
            $runs->start($document->latestVersion, RunTrigger::Manual, by: $request->user(), afresh: $afresh);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $afresh
            ? __('Interpreting again: its summaries and facts are written anew.')
            : __('Processing again.')]);

        return back();
    }
}
