<?php

namespace App\Services\Runs;

use App\Models\Answer;
use App\Models\Email;
use App\Models\Run;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * What stands between the emails of a thread: the runs each of them set off,
 * and what people said of the answers.
 */
class ThreadRuns
{
    public function __construct(
        private readonly RunPresenter $runs,
        private readonly RunDetails $details,
        private readonly RunClaims $claims,
    ) {}

    /**
     * By email: its reading, what that set off and the documents that came
     * with it. What an earlier reading learned still stands until something
     * takes its place, so it shows as well.
     *
     * @param  Collection<int, Email>  $thread
     * @return array<int, list<array<string, mixed>>>
     */
    public function runs(Collection $thread): array
    {
        $ids = $thread->pluck('id');

        $runs = Run::query()
            ->with([...RunPresenter::loads(), 'root', 'reading', 'answer', 'documentVersion.summary'])
            ->current()
            ->where(fn (Builder $query) => $query
                ->whereIn('email_id', $ids)
                ->orWhereHas('root', fn (Builder $root) => $root->whereIn('email_id', $ids)))
            ->orderBy('id')
            ->get();

        $byEmail = [];
        $claims = $this->claims->of($runs);

        foreach ($runs as $run) {
            $byEmail[(int) ($run->email_id ?? $run->root?->email_id)][] = [...$this->runs->run($run), 'details' => $this->details->of($run), 'claims' => $claims[$run->id] ?? null];
        }

        return $byEmail;
    }

    /**
     * By email: how whoever asked rated the answer, also one an answer since
     * took the place of, for that is the one they got.
     *
     * @param  Collection<int, Email>  $thread
     * @return array<int, list<array<string, mixed>>>
     */
    public function feedback(Collection $thread): array
    {
        $answers = Answer::query()
            ->with('run.email')
            ->whereNotNull('rated_at')
            ->whereHas('run', fn (Builder $run) => $run->whereIn('email_id', $thread->pluck('id')))
            ->orderBy('rated_at')
            ->get();

        $byEmail = [];

        foreach ($answers as $answer) {
            $email = $answer->run->email;

            $byEmail[(int) $email?->id][] = [
                'id' => $answer->id,
                'from' => $email?->senderName(),
                'rating' => $answer->rating?->value,
                'ratingLabel' => $answer->rating?->label(),
                'note' => $answer->rating_note,
                'at' => $answer->rated_at?->toIso8601String(),
            ];
        }

        return $byEmail;
    }
}
