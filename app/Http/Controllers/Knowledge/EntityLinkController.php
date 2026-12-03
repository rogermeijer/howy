<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\CorrectionAnswer;
use App\Enums\CorrectionStatus;
use App\Enums\EntityOrigin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Knowledge\CorrectLinkRequest;
use App\Http\Requests\Knowledge\LinkEntityRequest;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeTopic;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Knowledge\Entities\KnowledgeCorrections;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * An administrator says what a fact, a document, a mail or a folder is about.
 *
 * Typed bindings on both sides, so nothing of another account can be linked,
 * or linked to.
 */
class EntityLinkController extends Controller
{
    public function __construct(private readonly EntityLinks $links) {}

    public function fact(LinkEntityRequest $request, KnowledgeFact $fact): RedirectResponse
    {
        return $this->link($request, $fact);
    }

    public function document(LinkEntityRequest $request, Document $document, DocumentVersion $version): RedirectResponse
    {
        return $this->link($request, $version);
    }

    public function email(LinkEntityRequest $request, Email $email): RedirectResponse
    {
        return $this->link($request, $email);
    }

    public function topic(LinkEntityRequest $request, KnowledgeTopic $topic): RedirectResponse
    {
        return $this->link($request, $topic);
    }

    /**
     * A folder is linked for finding one's way only: taking that off changes
     * nothing anyone relies on. Knowledge and mail are corrected instead.
     */
    public function destroy(EntityLink $link): RedirectResponse
    {
        abort_if($link->knowledge_topic_id === null, 409);

        $this->links->unlink($link);

        return back();
    }

    /**
     * It is not about this: about another one, about the whole organisation,
     * or it does not belong here. What goes somewhere new is judged there
     * first.
     */
    public function correct(CorrectLinkRequest $request, EntityLink $link, KnowledgeCorrections $corrections): RedirectResponse
    {
        abort_if($link->knowledge_topic_id !== null || $link->statement_id !== null, 409);

        $answer = CorrectionAnswer::from((string) $request->validated('answer'));
        $to = $answer === CorrectionAnswer::Other ? Entity::query()->findOrFail($request->integer('entity_id')) : null;
        $correction = $corrections->correct($link, $answer, $to, $request->boolean('with_facts', true), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => match (true) {
            $answer === CorrectionAnswer::Outside => __('Ignored: it counts nowhere now. You can put it back.'),
            $correction->status !== CorrectionStatus::Applied => __('Howy first holds it against what is known there. Where something contradicts it, you decide on the check page.'),
            $to !== null => __('It is about :name now.', ['name' => $to->name]),
            default => __('It is about the whole organisation now.'),
        }]);

        return back();
    }

    private function link(LinkEntityRequest $request, KnowledgeFact|DocumentVersion|Email|KnowledgeTopic $target): RedirectResponse
    {
        $this->links->link(Entity::query()->findOrFail($request->integer('entity_id')), $target, EntityOrigin::Manual, $request->user());

        return back();
    }
}
