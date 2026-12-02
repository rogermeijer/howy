<?php

namespace App\Http\Controllers;

use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunTrigger;
use App\Models\Run;
use App\Services\Runs\RunAgain;
use App\Services\Runs\RunDetails;
use App\Services\Runs\RunPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * What Howy does and did, whatever set it off, for an account's admins.
 *
 * Typed bindings, so another account's run 404s through the tenant scope.
 */
class ActivityController extends Controller
{
    /**
     * One row per mail or upload: what it set off stands behind it. What was
     * read and led to nothing is left out unless asked for.
     */
    public function index(Request $request, RunPresenter $presenter): Response
    {
        $status = RunStatus::tryFrom($request->string('status')->toString());
        $kind = RunKind::tryFrom($request->string('kind')->toString());
        $trigger = RunTrigger::tryFrom($request->string('trigger')->toString());
        $all = $request->boolean('all');

        $runs = Run::query()
            ->current()
            ->whereNull('parent_id')
            ->with([...RunPresenter::loads(), 'currentChildren'])
            ->when($status !== null, fn (Builder $query) => $query->where('status', $status))
            ->when($trigger !== null, fn (Builder $query) => $query->where('trigger', $trigger))
            ->when($kind !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('kind', $kind)
                ->orWhereHas('currentChildren', fn (Builder $query) => $query->where('kind', $kind))))
            ->when(! $all && $status === null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('outcome', '!=', RunOutcome::NoAction)
                ->orWhereNull('outcome')
                ->orWhere('status', '!=', RunStatus::Done)))
            ->latest('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (Run $run): array => [
                ...$presenter->run($run),
                'children' => $run->currentChildren->map(fn (Run $child): array => [
                    'id' => $child->id,
                    'kind' => $child->kind->value,
                    'kindLabel' => $child->kind->label(),
                    'title' => $child->document_version_id !== null ? $child->title : null,
                    'status' => $child->status->value,
                    'statusLabel' => $child->status->label(),
                    'outcome' => $child->outcome?->value,
                    'outcomeLabel' => $child->outcome?->label(),
                ])->values()->all(),
            ]);

        return Inertia::render('activity/index', [
            'runs' => $runs,
            'filters' => [
                'status' => $status?->value,
                'kind' => $kind?->value,
                'trigger' => $trigger?->value,
                'all' => $all,
            ],
            'options' => [
                'statuses' => array_map(fn (RunStatus $item): array => ['value' => $item->value, 'label' => $item->label()], RunStatus::cases()),
                'kinds' => array_map(fn (RunKind $item): array => ['value' => $item->value, 'label' => $item->label()], RunKind::cases()),
                'triggers' => array_map(fn (RunTrigger $item): array => ['value' => $item->value, 'label' => $item->label()], RunTrigger::cases()),
            ],
        ]);
    }

    /**
     * A whole tree, from whichever of its runs was asked for, and the runs
     * that came before it.
     */
    public function show(Request $request, Run $run, RunPresenter $presenter, RunDetails $details): Response
    {
        $root = $run->root ?? $run;

        $loads = [...RunPresenter::loads(), 'reading', 'answer', 'documentVersion.summary'];
        // Nobody else sees what AI is used, or what it costs.
        $isSuperAdmin = $request->user()->isSuperAdmin();
        $present = fn (Run $item): array => [...$presenter->run($item), 'details' => $details->of($item, $isSuperAdmin)];

        $tree = Run::query()
            ->with($loads)
            ->where(fn (Builder $query) => $query->whereKey($root->id)->orWhere('root_id', $root->id))
            ->orderBy('id')
            ->get();

        $earlier = Run::query()
            ->with($loads)
            ->whereNotNull('superseded_at')
            ->where('kind', $root->kind)
            ->whereKeyNot($root->id)
            ->where(fn (Builder $query) => $query
                ->when($root->email_id !== null, fn (Builder $query) => $query->where('email_id', $root->email_id))
                ->when($root->document_version_id !== null, fn (Builder $query) => $query->where('document_version_id', $root->document_version_id))
                ->when($root->email_id === null && $root->document_version_id === null, fn (Builder $query) => $query->whereKey($root->previous_run_id)))
            ->latest('id')
            ->get();

        return Inertia::render('activity/show', [
            'currentId' => $run->id,
            'root' => $present($tree->firstWhere('id', $root->id) ?? $root),
            'children' => $tree->where('id', '!=', $root->id)->map($present)->values()->all(),
            'earlier' => $earlier->map($present)->values()->all(),
            'cost' => $isSuperAdmin ? $presenter->cost($tree->pluck('id')) : null,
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
}
