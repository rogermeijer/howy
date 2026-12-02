<?php

namespace Tests\Concerns;

use App\Facades\Tenancy;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Run;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Deciding on the check page, as an administrator does: on what is there when
 * it is opened.
 */
trait ChecksContributions
{
    /**
     * The check page's contribution, as someone in the account sees it.
     *
     * @return array<string, mixed>
     */
    protected function checkPage(User $user, Run $run): array
    {
        // Nothing leaves the test process to render it.
        config(['inertia.ssr.enabled' => false]);

        $response = $this->actingAs($user)->followingRedirects()->get(route('knowledge.contributions.show', $run));
        $response->assertOk();

        return $response->viewData('page')['props']['contribution'];
    }

    /**
     * @param  array<string, string|null>  $choices  by key
     */
    protected function chooseOnPage(User $user, Run $run, array $choices): TestResponse
    {
        return $this->actingAs($user)->patch(route('knowledge.contributions.choose', $run), [
            'seen' => $this->checkPage($user, $run)['seen'],
            'choices' => array_map(fn (string $key, ?string $choice): array => ['key' => $key, 'choice' => $choice], array_keys($choices), array_values($choices)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function approveOnPage(User $user, Run $run, array $data = []): TestResponse
    {
        return $this->actingAs($user)->post(route('knowledge.contributions.approve', $run), ['seen' => $this->checkPage($user, $run)['seen'], ...$data]);
    }

    protected function rejectOnPage(User $user, Run $run): TestResponse
    {
        return $this->actingAs($user)->post(route('knowledge.contributions.reject', $run), ['seen' => $this->checkPage($user, $run)['seen']]);
    }

    /**
     * The run a document, a version or a mail is checked by.
     */
    protected function runOf(Document|DocumentVersion|Email $subject): Run
    {
        return Tenancy::for($subject->account, fn (): Run => match (true) {
            $subject instanceof Document => DocumentVersion::query()->where('document_id', $subject->id)->latest('id')->firstOrFail()->currentRun()->firstOrFail(),
            $subject instanceof DocumentVersion => $subject->currentRun()->firstOrFail(),
            default => $subject->readRun()->firstOrFail(),
        });
    }
}
