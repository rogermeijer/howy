<?php

namespace App\Http\Controllers;

use App\Enums\CorrectionStatus;
use App\Enums\RunTrigger;
use App\Facades\Tenancy;
use App\Models\Entity;
use App\Models\EntityType;
use App\Models\KnowledgeCorrection;
use App\Models\Run;
use App\Services\Inbox\RunSheet;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Runs\RunAgain;
use App\Services\Runs\RunClaims;
use App\Services\Runs\RunDetails;
use App\Services\Runs\RunPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * A conversation in the inbox that is not a thread: an uploaded document with
 * every version of it, finding what is known about a client or project, or a
 * run of its own such as a correction. A mail's runs are shown in its thread.
 *
 * Typed bindings, so another account's run 404s through the tenant scope.
 */
class InboxRunController extends Controller
{
    public function show(Request $request, Run $run, RunPresenter $presenter, RunDetails $details, RunClaims $claims, EntityLinks $links, RunSheet $sheet): Response|RedirectResponse
    {
        $root = $run->root ?? $run;

        if ($root->email_id !== null) {
            return to_route('emails.show', ['email' => $root->email_id, 'run' => $run->id]);
        }

        $roots = $this->conversation($root);
        $isSuperAdmin = $request->user()->isSuperAdmin();
        $said = $claims->of($roots->flatMap(fn (Run $item): array => [$item, ...$item->currentChildren->all()]));
        $present = fn (Run $item): array => [...$presenter->run($item), 'details' => $details->of($item), 'claims' => $said[$item->id] ?? null];

        $current = $roots->whereNull('superseded_at')->values();
        $latest = $current->last() ?? $root;
        $version = $latest->documentVersion;
        $entity = $latest->entity_id === null ? null : Entity::query()->with('type')->find($latest->entity_id);
        $kind = $latest->entity_type_id === null ? null : EntityType::query()->find($latest->entity_type_id);
        $correction = KnowledgeCorrection::query()
            ->with(['entity', 'toEntity'])
            ->whereIn('status', [CorrectionStatus::Judging, CorrectionStatus::Waiting])
            ->where(fn (Builder $query) => $query
                ->whereIn('run_id', $roots->pluck('id'))
                ->when($version !== null, fn (Builder $query) => $query->orWhere('document_id', $version?->document_id)))
            ->latest('id')
            ->first();

        // Each run with what it set off, and before a document's run the version it works on.
        $items = [];
        $shownVersion = null;

        foreach ($current as $item) {
            if ($item->document_version_id !== null && $item->document_version_id !== $shownVersion) {
                $shownVersion = $item->document_version_id;
                $items[] = ['type' => 'version', 'key' => 'version-'.$item->id, 'version' => $this->version($item)];
            }

            foreach ([$item, ...$item->currentChildren->sortBy('id')->all()] as $one) {
                $items[] = ['type' => 'run', 'key' => 'run-'.$one->id, 'run' => $present($one)];
            }
        }

        return Inertia::render('inbox/run', [
            'currentId' => $run->id,
            'title' => $version?->document->title ?? $root->title ?? $root->kind->label(),
            'triggerLabel' => $root->trigger->label(),
            'people' => array_values(array_unique(array_filter($roots->map(fn (Run $item): ?string => $item->triggeredBy?->name)->all()))),
            'documentId' => $version?->document_id,
            'about' => match (true) {
                $version !== null => $links->chips($version->entityLinks()->with('entity.type')->get()),
                $entity !== null => [['linkId' => null, 'id' => $entity->id, 'name' => $entity->name, 'type' => $entity->type->name]],
                $kind !== null => [['linkId' => null, 'id' => null, 'name' => $kind->name, 'type' => __('every one')]],
                default => [],
            },
            'moving' => $correction === null ? null : ['from' => $correction->entity?->name, 'to' => $correction->toEntity?->name],
            // Only the account's admins decide what goes into the knowledge base.
            'canReview' => $request->user()->isAdminOf(Tenancy::account()),
            'items' => $items,
            'earlier' => $roots->whereNotNull('superseded_at')->sortByDesc('id')->map($present)->values()->all(),
            'sheet' => fn (): ?array => $sheet->of($request, $isSuperAdmin),
        ]);
    }

    public function rerun(Request $request, Run $run, RunAgain $again): RedirectResponse
    {
        try {
            $again->start($run, $request->user());
        } catch (InvalidArgumentException) {
            abort(409, __('This cannot be run again now.'));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Running again.')]);

        return back();
    }

    /**
     * Every run, current or not, that nothing else set off and that belongs
     * to the same conversation as this one: the same document, the same one
     * whose knowledge it finds, or just itself. Oldest first.
     *
     * @return Collection<int, Run>
     */
    private function conversation(Run $root): Collection
    {
        $documentId = $root->documentVersion?->document_id;

        return Run::query()
            ->with([...RunPresenter::loads(), 'reading', 'answer', 'documentVersion.summary', 'currentChildren' => fn ($query) => $query->with([...RunPresenter::loads(), 'reading', 'answer', 'documentVersion.summary'])])
            ->whereNull('parent_id')
            ->whereNull('email_id')
            ->where(fn (Builder $query) => match (true) {
                $documentId !== null => $query->whereHas('documentVersion', fn (Builder $version) => $version->where('document_id', $documentId)),
                $root->entity_id !== null && $root->trigger === RunTrigger::Entity => $query->where('entity_id', $root->entity_id)->whereNull('entity_type_id'),
                $root->entity_type_id !== null && $root->trigger === RunTrigger::Entity => $query->where('entity_type_id', $root->entity_type_id)->whereNull('entity_id'),
                default => $query->whereKey($root->id),
            })
            ->orderBy('id')
            ->get();
    }

    /**
     * The version a document's run works on, as the timeline shows it.
     *
     * @return array<string, mixed>
     */
    private function version(Run $run): array
    {
        $version = $run->documentVersion;

        return [
            'id' => $version?->id,
            'documentId' => $version?->document_id,
            'title' => $version?->document->title,
            'filename' => $version?->original_filename,
            'number' => $version?->version_number,
            'by' => $run->triggeredBy?->name,
            'trigger' => $run->trigger->value,
            'triggerLabel' => $run->trigger->label(),
            'at' => $run->created_at?->toIso8601String(),
        ];
    }
}
