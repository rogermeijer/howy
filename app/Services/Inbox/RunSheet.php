<?php

namespace App\Services\Inbox;

use App\Models\Run;
use App\Services\Runs\RunClaims;
use App\Services\Runs\RunDetails;
use App\Services\Runs\RunPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Everything about one run, for the sheet that opens over a timeline: its
 * steps, what it decided and on what grounds, the times it ran before, and for
 * super-admins what the AI behind it cost. Asked for with `?run=`.
 */
class RunSheet
{
    public function __construct(
        private readonly RunPresenter $presenter,
        private readonly RunDetails $details,
        private readonly RunClaims $claims,
    ) {}

    /**
     * @return array{run: array<string, mixed>, earlier: list<array<string, mixed>>, cost: array{calls: int, tokens: int, costMicros: int}|null}|null
     */
    public function of(Request $request, bool $isSuperAdmin): ?array
    {
        $id = $request->integer('run');
        $loads = [...RunPresenter::loads(), 'reading', 'answer', 'documentVersion.summary'];
        // Scoped: another account's run is not found.
        $run = $id > 0 ? Run::query()->with($loads)->find($id) : null;

        if ($run === null) {
            return null;
        }

        // Nobody else sees what AI is used, or what it costs.
        $claims = $this->claims->of([$run]);
        $present = fn (Run $item): array => [...$this->presenter->run($item), 'details' => $this->details->of($item, $isSuperAdmin), 'claims' => $claims[$item->id] ?? null];

        $before = array_filter([
            'email_id' => $run->email_id,
            'document_version_id' => $run->document_version_id,
            'id' => $run->previous_run_id,
        ]);

        $earlier = $before === [] ? collect() : Run::query()
            ->with($loads)
            ->whereNotNull('superseded_at')
            ->where('kind', $run->kind)
            ->whereKeyNot($run->id)
            ->where(function (Builder $query) use ($before): void {
                foreach ($before as $column => $value) {
                    $query->orWhere($column, $value);
                }
            })
            ->latest('id')
            ->get();

        return [
            'run' => $present($run),
            'earlier' => array_values($earlier->map($present)->all()),
            'cost' => $isSuperAdmin ? $this->presenter->cost(collect([$run->id])) : null,
        ];
    }
}
