<?php

namespace Tests\Feature\Knowledge;

use App\Enums\CorrectionAnswer;
use App\Enums\CorrectionStatus;
use App\Enums\RunKind;
use App\Enums\RunTrigger;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Entity;
use App\Models\EntityLink;
use App\Models\KnowledgeCorrection;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\User;
use App\Services\Knowledge\Entities\EntityLinks;
use App\Services\Runs\RunLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Another account's knowledge cannot be corrected, ignored or put back, and
 * its corrections cannot be looked at or decided on. Members read, only
 * administrators correct.
 */
class EntityCorrectionIsolationTest extends TestCase
{
    use RefreshDatabase;

    private Account $ours;

    private Account $theirs;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->ours = Account::factory()->create();
        $this->theirs = Account::factory()->create();
        $this->admin = User::factory()->withAccount($this->ours)->create();
    }

    public function test_another_accounts_knowledge_and_corrections_404(): void
    {
        [$fact, $document, $link, $run] = $this->knowledgeOf($this->theirs);

        $this->actingAs($this->admin);
        $this->post(route('knowledge.entity-links.correct', $link), ['answer' => 'company'])->assertNotFound();
        $this->post(route('knowledge.facts.ignore', $fact))->assertNotFound();
        $this->delete(route('knowledge.facts.restore', $fact))->assertNotFound();
        $this->post(route('knowledge.documents.ignore', $document))->assertNotFound();
        $this->delete(route('knowledge.documents.restore', $document))->assertNotFound();
        $this->get(route('knowledge.contributions.show', $run))->assertNotFound();
        $this->patch(route('knowledge.contributions.correction', $run), ['fact_id' => $fact->id, 'choice' => 'keep'])->assertNotFound();
        $this->post(route('knowledge.contributions.approve', $run), ['seen' => ['correction' => str_repeat('a', 64)]])->assertNotFound();
        $this->post(route('knowledge.contributions.reject', $run), ['seen' => ['correction' => str_repeat('a', 64)]])->assertNotFound();

        Tenancy::for($this->theirs, function () use ($fact, $document): void {
            $this->assertSame(1, EntityLink::query()->where('knowledge_fact_id', $fact->id)->count());
            $this->assertFalse($document->refresh()->isIgnored());
            $this->assertSame(CorrectionStatus::Waiting, KnowledgeCorrection::query()->sole()->status);
        });
    }

    public function test_it_is_not_about_another_accounts_client(): void
    {
        [, , $link] = $this->knowledgeOf($this->ours);
        $theirs = Tenancy::for($this->theirs, fn () => Entity::factory()->create());

        $this->actingAs($this->admin)
            ->post(route('knowledge.entity-links.correct', $link), ['answer' => 'other', 'entity_id' => $theirs->id])
            ->assertSessionHasErrors('entity_id');
    }

    public function test_members_read_a_correction_and_administrators_decide(): void
    {
        [$fact, $document, $link, $run] = $this->knowledgeOf($this->ours);
        $member = User::factory()->withAccount($this->ours, isAdmin: false)->create();

        $this->actingAs($member);
        $this->get(route('knowledge.contributions.show', $run))->assertInertia(fn (Assert $page) => $page
            ->component('knowledge/correction')
            ->where('canManage', false));
        $this->post(route('knowledge.entity-links.correct', $link), ['answer' => 'company'])->assertForbidden();
        $this->post(route('knowledge.facts.ignore', $fact))->assertForbidden();
        $this->post(route('knowledge.documents.ignore', $document))->assertForbidden();
        $this->patch(route('knowledge.contributions.correction', $run), ['fact_id' => $fact->id, 'choice' => 'keep'])->assertForbidden();
        $this->post(route('knowledge.contributions.approve', $run), ['seen' => ['correction' => str_repeat('a', 64)]])->assertForbidden();
    }

    public function test_a_choice_is_only_about_a_fact_of_the_correction(): void
    {
        [, , , $run] = $this->knowledgeOf($this->ours);
        $other = Tenancy::for($this->ours, fn () => KnowledgeFact::factory()->create());

        $this->actingAs($this->admin)
            ->patch(route('knowledge.contributions.correction', $run), ['fact_id' => $other->id, 'choice' => 'keep'])
            ->assertSessionHasErrors('fact_id');
    }

    /**
     * A fact about a client, a published document, and a correction of the
     * fact that waits.
     *
     * @return array{KnowledgeFact, Document, EntityLink, Run}
     */
    private function knowledgeOf(Account $account): array
    {
        return Tenancy::for($account, function (): array {
            $entity = Entity::factory()->create(['name' => 'Acme']);
            $fact = KnowledgeFact::factory()->create();
            $link = app(EntityLinks::class)->link($entity, $fact);
            $document = Document::factory()->withVersion()->create();
            app(EntityLinks::class)->link($entity, DocumentVersion::query()->findOrFail($document->current_version_id));

            $run = app(RunLedger::class)->start(RunKind::Correct, RunTrigger::Manual, title: 'Correctie');
            KnowledgeCorrection::create([
                'entity_id' => $entity->id,
                'knowledge_fact_id' => $fact->id,
                'answer' => CorrectionAnswer::Company,
                'status' => CorrectionStatus::Waiting,
                'fact_ids' => [$fact->id],
                'conflicts' => [['fact' => $fact->id, 'known' => null, 'explanation' => null, 'holds' => null, 'choice' => null]],
                'run_id' => $run->id,
            ]);

            return [$fact, $document, $link, $run];
        });
    }
}
