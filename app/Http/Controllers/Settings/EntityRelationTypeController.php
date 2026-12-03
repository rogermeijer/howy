<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\EntityRelationTypeRequest;
use App\Models\EntityRelationType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

/**
 * How what an account keeps track of can relate. One in use is not removed.
 */
class EntityRelationTypeController extends Controller
{
    public function store(EntityRelationTypeRequest $request): RedirectResponse
    {
        EntityRelationType::create($request->validated());

        return back();
    }

    public function update(EntityRelationTypeRequest $request, EntityRelationType $relationType): RedirectResponse
    {
        $relationType->update($request->validated());

        return back();
    }

    public function destroy(EntityRelationType $relationType): RedirectResponse
    {
        if ($relationType->relations()->exists()) {
            throw ValidationException::withMessages(['relation' => __('This is still in use.')]);
        }

        $relationType->delete();

        return back();
    }
}
