<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\RunKind;
use App\Enums\RunStatus;
use App\Enums\RunTrigger;
use App\Http\Controllers\Controller;
use App\Jobs\Knowledge\LinkKnowledge;
use App\Models\Entity;
use App\Models\EntityType;
use App\Models\Run;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Entities\ExistingKnowledge;
use App\Services\Runs\RunLedger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Administrators have Howy find what is known already about a client, a
 * project or a whole kind, and take back what that linked.
 */
class LinkRunController extends Controller
{
    public function __construct(private readonly RunLedger $ledger) {}

    public function entity(Request $request, Entity $entity): RedirectResponse
    {
        $this->start($request, $entity->name, ['entity_id' => $entity->id]);

        return back();
    }

    public function type(Request $request, EntityType $entityType): RedirectResponse
    {
        $this->start($request, $entityType->name, ['entity_type_id' => $entityType->id]);

        return back();
    }

    /**
     * What it linked goes again; what it asked is not asked any more.
     */
    public function destroy(Run $run, ExistingKnowledge $knowledge, EntityLinks $links): RedirectResponse
    {
        abort_unless($run->kind === RunKind::Link && ! $run->status->isActive(), 409);

        $count = $knowledge->undo($run, $links);
        $this->ledger->supersede($run);

        Inertia::flash('toast', ['type' => 'success', 'message' => $count === 1 ? __('1 link was taken back.') : __(':count links were taken back.', ['count' => $count])]);

        return back();
    }

    /**
     * @param  array<string, int>  $on
     */
    private function start(Request $request, string $title, array $on): void
    {
        $busy = Run::query()->current()->where('kind', RunKind::Link)->whereIn('status', RunStatus::active())
            ->where(fn (Builder $query) => $query->where($on))
            ->exists();

        if ($busy) {
            throw ValidationException::withMessages(['run' => __('Howy is already looking.')]);
        }

        $run = DB::transaction(function () use ($request, $title, $on): Run {
            $run = $this->ledger->start(RunKind::Link, RunTrigger::Entity, by: $request->user(), title: $title);
            $run->update($on);

            return $run;
        });

        LinkKnowledge::dispatch($run->id);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Howy is looking for what is known already.')]);
    }
}
