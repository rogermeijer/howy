<?php

namespace Tests\Feature\Knowledge;

use App\Enums\FactStatus;
use App\Enums\KnowledgeFit;
use App\Enums\KnowledgeOrigin;
use App\Facades\Tenancy;
use App\Jobs\Knowledge\RefreshKnowledgeProfile;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\KnowledgeFact;
use App\Models\KnowledgeProfile;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\DocumentFitJudge;
use App\Services\Knowledge\Ai\Agents\KnowledgeProfiler;
use App\Services\Knowledge\Profile\KnowledgeProfileWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\TestCase;

/**
 * What the knowledge base is about: kept by Howy from what was approved, until
 * an administrator writes it themselves.
 */
class KnowledgeProfileTest extends TestCase
{
    use FakesKnowledgeAi, RefreshDatabase;

    private Account $account;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        $this->fakeKnowledgeAi();
        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();
    }

    public function test_it_is_written_from_what_is_approved_and_nothing_else(): void
    {
        $this->document('Personeelshandboek');
        Tenancy::for($this->account, fn () => DocumentVersion::factory()->awaitingReview()->create(['document_id' => Document::factory()->create(['title' => 'Privacy policy van een ander'])->id]));
        $this->mailFact('Op vrijdag is het kantoor dicht.', FactStatus::Supplementary);
        $this->mailFact('Nog niet goedgekeurd.', FactStatus::Proposed);

        $this->assertTrue($this->refresh());

        KnowledgeProfiler::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, 'Personeelshandboek')
            && str_contains($prompt->prompt, 'Op vrijdag is het kantoor dicht.')
            && ! str_contains($prompt->prompt, 'Privacy policy van een ander')
            && ! str_contains($prompt->prompt, 'Nog niet goedgekeurd.'));

        $profile = $this->profile();
        $this->assertSame('De kennisbank van Noordkade, een installatiebedrijf.', $profile?->text);
        $this->assertSame(KnowledgeOrigin::Ai, $profile?->origin);
    }

    public function test_nothing_approved_is_nothing_to_say(): void
    {
        $this->assertFalse($this->refresh());
        $this->assertNull($this->profile()?->text);
        KnowledgeProfiler::assertNeverPrompted();
    }

    public function test_the_same_material_is_not_written_twice_and_new_material_builds_on_the_text(): void
    {
        $this->document('Personeelshandboek');
        $this->refresh();
        KnowledgeProfiler::fake(fn () => $this->fail('Written twice from the same material.'));
        $this->assertFalse($this->refresh());

        KnowledgeProfiler::fake(fn (): array => ['description' => 'Nu ook over veiligheid.']);
        $this->document('Veiligheidsplan');

        $this->assertTrue($this->refresh());
        KnowledgeProfiler::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, "<current>\nDe kennisbank van Noordkade, een installatiebedrijf.\n</current>"));
        $this->assertSame('Nu ook over veiligheid.', $this->profile()?->text);
    }

    public function test_what_an_administrator_wrote_is_left_alone_until_they_hand_it_back(): void
    {
        $this->document('Personeelshandboek');
        $this->refresh();

        $this->actingAs($this->admin)
            ->patch(route('account.knowledge-profile.update'), ['text' => 'Wij zijn Noordkade en ook dochterbedrijf Zuidkade.'])
            ->assertSessionHasNoErrors();

        $this->document('Veiligheidsplan');
        $this->assertFalse($this->refresh());
        $this->assertSame('Wij zijn Noordkade en ook dochterbedrijf Zuidkade.', $this->profile()?->text);

        $this->get(route('settings'))->assertInertia(fn (Assert $page) => $page
            ->where('knowledgeProfile.text', 'Wij zijn Noordkade en ook dochterbedrijf Zuidkade.')
            ->where('knowledgeProfile.isManual', true)
            ->where('knowledgeProfile.writtenBy', $this->admin->name));

        KnowledgeProfiler::fake(fn (): array => ['description' => 'Door Howy geschreven.']);
        $this->delete(route('account.knowledge-profile.destroy'))->assertSessionHasNoErrors();

        // Anew, not from the words of the administrator.
        KnowledgeProfiler::assertNotPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, 'Zuidkade'));
        $this->assertSame('Door Howy geschreven.', $this->profile()?->text);
        $this->assertSame(KnowledgeOrigin::Ai, $this->profile()?->origin);
        $this->assertNull($this->profile()?->edited_by_user_id);
    }

    public function test_handed_back_it_says_it_is_being_written_until_it_is(): void
    {
        $this->document('Personeelshandboek');
        $this->refresh();
        $this->actingAs($this->admin)->patch(route('account.knowledge-profile.update'), ['text' => 'Wij zijn Noordkade en ook dochterbedrijf Zuidkade.']);

        Queue::fake([RefreshKnowledgeProfile::class]);
        $this->delete(route('account.knowledge-profile.destroy'))->assertRedirect(route('settings'));

        $this->get(route('settings'))->assertInertia(fn (Assert $page) => $page
            ->where('knowledgeProfile.isManual', false)
            ->where('knowledgeProfile.isBeingWritten', true)
            ->where('knowledgeProfile.text', 'Wij zijn Noordkade en ook dochterbedrijf Zuidkade.'));

        $this->refresh();

        $this->get(route('settings'))->assertInertia(fn (Assert $page) => $page
            ->where('knowledgeProfile.isBeingWritten', false)
            ->where('knowledgeProfile.text', 'De kennisbank van Noordkade, een installatiebedrijf.'));
    }

    public function test_what_waits_is_judged_again_when_it_changes(): void
    {
        $waiting = Tenancy::for($this->account, fn () => DocumentVersion::factory()->awaitingReview()->create([
            'fit' => ['verdict' => 'misfit', 'reason' => 'Van Zuidkade.', 'sections' => 0, 'unfitting' => 0, 'headings' => []],
        ]));

        $this->actingAs($this->admin)
            ->patch(route('account.knowledge-profile.update'), ['text' => 'Wij zijn Noordkade en ook dochterbedrijf Zuidkade.'])
            ->assertSessionHasNoErrors();

        DocumentFitJudge::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, 'dochterbedrijf Zuidkade'));
        $this->assertSame(KnowledgeFit::Fits, Tenancy::for($this->account, fn () => $waiting->fresh()?->knowledgeFit()));
    }

    public function test_with_nothing_left_to_hold_it_against_a_judgement_goes(): void
    {
        $this->document('Personeelshandboek');
        $this->refresh();
        $waiting = Tenancy::for($this->account, fn () => DocumentVersion::factory()->awaitingReview()->create([
            'fit' => ['verdict' => 'misfit', 'reason' => 'Van een ander.', 'sections' => 0, 'unfitting' => 0, 'headings' => []],
        ]));

        $document = Tenancy::for($this->account, fn () => Document::query()->whereNotNull('current_version_id')->sole());
        $this->actingAs($this->admin)->delete(route('knowledge.documents.destroy', $document), ['facts' => 'remove'])->assertSessionHasNoErrors();

        $this->assertNull($this->profile()?->text);
        $this->assertNull(Tenancy::for($this->account, fn () => $waiting->fresh()?->fit));
    }

    public function test_everyone_sees_it_and_only_administrators_change_it(): void
    {
        $this->document('Personeelshandboek');
        $this->refresh();
        $member = User::factory()->withAccount($this->account, isAdmin: false)->create();

        $this->actingAs($member)->get(route('settings'))
            ->assertInertia(fn (Assert $page) => $page->where('knowledgeProfile.text', 'De kennisbank van Noordkade, een installatiebedrijf.'));
        $this->patch(route('account.knowledge-profile.update'), ['text' => 'Iets heel anders dan het was.'])->assertForbidden();
        $this->delete(route('account.knowledge-profile.destroy'))->assertForbidden();
    }

    public function test_the_text_has_a_minimum_and_a_maximum(): void
    {
        $this->actingAs($this->admin);

        foreach (['', 'Kort.', str_repeat('a', (int) config('knowledge.fit.profile_max_chars') + 1)] as $text) {
            $this->patch(route('account.knowledge-profile.update'), ['text' => $text])->assertSessionHasErrors('text');
        }
    }

    public function test_removing_a_document_brings_it_up_to_date(): void
    {
        Queue::fake([RefreshKnowledgeProfile::class]);

        $this->document('Personeelshandboek');
        $document = Tenancy::for($this->account, fn () => Document::query()->sole());
        $this->actingAs($this->admin)->delete(route('knowledge.documents.destroy', $document), ['facts' => 'remove'])->assertSessionHasNoErrors();

        Queue::assertPushed(RefreshKnowledgeProfile::class, 1);
    }

    public function test_another_accounts_text_is_neither_seen_used_nor_changed(): void
    {
        $theirs = Account::factory()->create();
        Tenancy::for($theirs, fn () => KnowledgeProfile::create(['text' => 'Van een ander account.', 'origin' => KnowledgeOrigin::Manual]));
        Tenancy::for($theirs, fn () => Document::factory()->withVersion()->create(['title' => 'Hun handboek']));

        $this->actingAs($this->admin)->get(route('settings'))
            ->assertInertia(fn (Assert $page) => $page->where('knowledgeProfile.text', null)->where('knowledgeProfile.isManual', false));

        $this->document('Personeelshandboek');
        $this->refresh();
        KnowledgeProfiler::assertNotPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, 'Hun handboek') || str_contains($prompt->prompt, 'ander account'));

        $this->patch(route('account.knowledge-profile.update'), ['text' => 'Dit is alleen van ons account.', 'account_id' => $theirs->id])->assertSessionHasNoErrors();
        $this->delete(route('account.knowledge-profile.destroy'))->assertSessionHasNoErrors();

        $this->assertSame('Van een ander account.', Tenancy::for($theirs, fn () => KnowledgeProfile::query()->sole()->text));
        $this->assertSame(KnowledgeOrigin::Manual, Tenancy::for($theirs, fn () => KnowledgeProfile::query()->sole()->origin));
    }

    private function document(string $title): void
    {
        Tenancy::for($this->account, fn () => Document::factory()->withVersion()->create(['title' => $title]));
    }

    private function mailFact(string $statement, FactStatus $status): void
    {
        Tenancy::for($this->account, fn () => KnowledgeFact::factory()->create([
            'source_type' => 'email',
            'source_id' => Email::factory()->create()->id,
            'document_id' => null,
            'document_version_id' => null,
            'section_id' => null,
            'statement' => $statement,
            'status' => $status,
        ]));
    }

    private function refresh(): bool
    {
        return Tenancy::for($this->account, fn () => app(KnowledgeProfileWriter::class)->refresh());
    }

    private function profile(): ?KnowledgeProfile
    {
        return Tenancy::for($this->account, fn () => KnowledgeProfile::query()->first());
    }
}
