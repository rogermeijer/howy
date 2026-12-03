<?php

namespace App\Http\Controllers\Knowledge;

use App\Enums\EntityIdentifierKind;
use App\Enums\EntityOrigin;
use App\Http\Controllers\Controller;
use App\Http\Requests\Knowledge\StoreEntityIdentifierRequest;
use App\Models\Entity;
use App\Models\EntityIdentifier;
use App\Services\Knowledge\Entities\EntityCatalog;
use Illuminate\Http\RedirectResponse;

/**
 * What an entity is recognised by. Its name goes by the entity itself.
 */
class EntityIdentifierController extends Controller
{
    public function store(StoreEntityIdentifierRequest $request, Entity $entity, EntityCatalog $catalog): RedirectResponse
    {
        $catalog->identify($entity, EntityIdentifierKind::from($request->validated('kind')), $request->validated('value'), EntityOrigin::Manual, $request->user());

        return back();
    }

    public function destroy(Entity $entity, EntityIdentifier $identifier): RedirectResponse
    {
        abort_if($identifier->kind === EntityIdentifierKind::Name, 409, __('Its name is changed on the entity itself.'));

        $identifier->delete();

        return back();
    }
}
