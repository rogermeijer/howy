<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\KnowledgeProfileUpdateRequest;
use App\Services\Knowledge\Profile\KnowledgeProfileWriter;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/**
 * What the knowledge base is about: an administrator chooses to write it
 * themselves, and from then on keeps it up to date, or leaves it to Howy again.
 */
class KnowledgeProfileController extends Controller
{
    public function update(KnowledgeProfileUpdateRequest $request, KnowledgeProfileWriter $profiles): RedirectResponse
    {
        $profiles->write($request->validated('text'), $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Saved. What waits for approval is held against it again.')]);

        return to_route('settings');
    }

    public function destroy(KnowledgeProfileWriter $profiles): RedirectResponse
    {
        $profiles->handBack();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Howy keeps it up to date again.')]);

        return to_route('settings');
    }
}
