<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\MentionAnswer;
use App\Enums\RunKind;
use App\Facades\Tenancy;
use App\Http\Controllers\Controller;
use App\Http\Requests\Knowledge\AnswerMentionRequest;
use App\Http\Requests\Knowledge\ContributionChoicesRequest;
use App\Http\Requests\Knowledge\CorrectionChoiceRequest;
use App\Http\Requests\Knowledge\DecideContributionRequest;
use App\Models\Entity;
use App\Models\EntityMention;
use App\Models\EntityType;
use App\Models\KnowledgeCorrection;
use App\Models\Run;
use App\Services\Knowledge\Entities\CorrectionPresenter;
use App\Services\Knowledge\Entities\KnowledgeCorrections;
use App\Services\Knowledge\Review\Contribution\ContributionChoices;
use App\Services\Knowledge\Review\Contribution\ContributionClaims;
use App\Services\Knowledge\Review\Contribution\ContributionPresenter;
use App\Services\Knowledge\Review\Contribution\ContributionReview;
use App\Services\Knowledge\Review\Contribution\Contributions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The one place where what a mail or upload brought is checked and approved:
 * everything of it on one page. Known by the run at its top; any other run of
 * it leads there, so a link from a thread, a document or an older reading
 * keeps working. Everyone in the account reads it, its administrators decide.
 *
 * Typed bindings, so another account's run 404s through the tenant scope.
 */
class ContributionController extends Controller
{
    public function __construct(private readonly Contributions $contributions) {}

    public function show(Request $request, Run $run, ContributionPresenter $presenter): Response|RedirectResponse
    {
        $root = $this->contributions->rootOf($run);

        if ($root->id !== $run->id) {
            return to_route('knowledge.contributions.show', $root->id);
        }

        // What a person said something is about after all: its own page.
        if ($root->kind === RunKind::Correct) {
            return Inertia::render('knowledge/correction', [
                'correction' => fn () => app(CorrectionPresenter::class)->page($this->correctionOf($root)),
                'canManage' => $request->user()->isAdminOf(Tenancy::account()),
            ]);
        }

        $contribution = $this->contributions->of($root);

        if ($contribution->isEmpty()) {
            // It only answered, say: there is nothing of it to check.
            $moved = $this->contributions->movedTo($root) ?? abort(404);

            return to_route('knowledge.contributions.show', $this->contributions->rootOf($moved)->id);
        }

        return Inertia::render('knowledge/contribution', [
            'contribution' => fn () => $presenter->page($contribution, ContributionClaims::of($contribution)),
            'canManage' => $request->user()->isAdminOf(Tenancy::account()),
        ]);
    }

    public function choose(ContributionChoicesRequest $request, Run $run, ContributionChoices $choices): RedirectResponse
    {
        $choices->save($this->contributions->rootOf($run), $request->validated('choices'), $request->validated('seen'));

        return back();
    }

    /**
     * What a name in it is: a client it knows, a new one, or nothing to keep
     * track of.
     */
    public function answer(AnswerMentionRequest $request, Run $run, EntityMention $mention, ContributionChoices $choices): RedirectResponse
    {
        $answer = $request->validated('answer');

        $choices->answer(
            $this->contributions->rootOf($run),
            $mention,
            $request->validated('seen'),
            $request->user(),
            $answer === null ? null : MentionAnswer::from($answer),
            Entity::query()->find($request->integer('entity_id')),
            EntityType::query()->find($request->integer('type_id')),
            $request->validated('name'),
            $request->boolean('remember'),
        );

        return back();
    }

    /**
     * Where a fact of a correction goes that contradicts what holds there.
     */
    public function correction(CorrectionChoiceRequest $request, Run $run, KnowledgeCorrections $corrections): RedirectResponse
    {
        $corrections->choose($this->correctionOf($this->contributions->rootOf($run)), $request->integer('fact_id'), (string) $request->validated('choice'));

        return back();
    }

    public function approve(DecideContributionRequest $request, Run $run, ContributionReview $review): RedirectResponse
    {
        $root = $this->contributions->rootOf($run);

        if ($root->kind === RunKind::Correct) {
            app(KnowledgeCorrections::class)->approve($this->correctionOf($root), $request->user(), (string) ($request->validated('seen')['correction'] ?? ''));
            Inertia::flash('toast', ['type' => 'success', 'message' => __('Approved: what it is about is corrected.')]);

            return to_route('knowledge.contributions.show', $root->id);
        }

        $added = $review->approve($root, $request->user(), $request->validated('seen'), $request->boolean('confirmed'));

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $added === 1 ? __('Approved: 1 fact is now in the knowledge base.') : __('Approved: :count facts are now in the knowledge base.', ['count' => $added]),
        ]);

        return to_route('knowledge.contributions.show', $root->id);
    }

    public function reject(DecideContributionRequest $request, Run $run, ContributionReview $review): RedirectResponse
    {
        $root = $this->contributions->rootOf($run);

        if ($root->kind === RunKind::Correct) {
            app(KnowledgeCorrections::class)->drop($this->correctionOf($root), $request->user());
            Inertia::flash('toast', ['type' => 'success', 'message' => __('It stays as it was.')]);

            return to_route('knowledge.contributions.show', $root->id);
        }

        $review->reject($root, $request->user(), $request->validated('seen'));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Kept out of the knowledge base.')]);

        return to_route('knowledge.contributions.show', $root->id);
    }

    private function correctionOf(Run $root): KnowledgeCorrection
    {
        return KnowledgeCorrection::query()->where('run_id', $root->id)->firstOrFail();
    }
}
