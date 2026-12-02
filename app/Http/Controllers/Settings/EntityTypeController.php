<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\EntityTypeRequest;
use App\Models\EntityType;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The kinds of things an account keeps track of. One in use is not removed;
 * removing one takes the ways it could relate to others with it.
 */
class EntityTypeController extends Controller
{
    public function store(EntityTypeRequest $request): RedirectResponse
    {
        EntityType::create([...$request->validated(), 'sort_order' => (int) EntityType::query()->max('sort_order') + 1]);

        return back();
    }

    public function update(EntityTypeRequest $request, EntityType $entityType): RedirectResponse
    {
        $entityType->update($request->validated());

        return back();
    }

    public function destroy(EntityType $entityType): RedirectResponse
    {
        if ($entityType->isInUse()) {
            throw ValidationException::withMessages(['type' => __('This is still in use.')]);
        }

        DB::transaction(function () use ($entityType): void {
            $entityType->relationTypes()->delete();
            $entityType->delete();
        });

        return back();
    }
}
