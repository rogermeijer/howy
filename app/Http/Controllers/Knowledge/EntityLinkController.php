<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\EntityOrigin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Knowledge\LinkEntityRequest;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeTopic;
use App\Services\Knowledge\Entities\EntityLinks;
use Illuminate\Http\RedirectResponse;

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

    public function destroy(EntityLink $link): RedirectResponse
    {
        $this->links->unlink($link);

        return back();
    }

    private function link(LinkEntityRequest $request, KnowledgeFact|DocumentVersion|Email|KnowledgeTopic $target): RedirectResponse
    {
        $this->links->link(Entity::query()->findOrFail($request->integer('entity_id')), $target, EntityOrigin::Manual, $request->user());

        return back();
    }
}
