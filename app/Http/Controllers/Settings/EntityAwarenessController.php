<?php

namespace App\Http\Controllers\Settings;

use App\Facades\Tenancy;
use App\Http\Controllers\Controller;
use App\Services\Knowledge\Entities\EntityAwareness;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * An administrator switches on, or off, keeping track of which client or
 * project knowledge is about.
 */
class EntityAwarenessController extends Controller
{
    public function update(Request $request, EntityAwareness $awareness): RedirectResponse
    {
        $request->validate([
            'enabled' => ['required', 'boolean'],
            // What to start with, asked as long as there are no kinds.
            'examples' => ['sometimes', 'array', 'list'],
            'examples.*' => ['string', Rule::in(EntityAwareness::EXAMPLES)],
            'related' => ['sometimes', 'boolean'],
        ]);
        $account = Tenancy::account();

        $request->boolean('enabled')
            ? $awareness->enable($account, array_values(array_map(strval(...), $request->array('examples'))), $request->boolean('related'))
            : $awareness->disable($account);

        Inertia::flash('toast', ['type' => 'success', 'message' => $request->boolean('enabled') ? __('Switched on.') : __('Switched off.')]);

        return back();
    }
}
