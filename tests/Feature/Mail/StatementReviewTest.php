<?php

namespace Tests\Feature\Mail;

use App\Enums\FactStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Email;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\Statement;
use App\Models\User;
use App\Services\Knowledge\Ai\Agents\KnowledgeProfiler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\Concerns\ChecksContributions;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\Concerns\ReadsMail;
use Tests\TestCase;

/**
 * Nothing from mail reaches the knowledge base until an administrator of the
 * account approves it, on the check page (ContributionReviewTest).
 */
class StatementReviewTest extends TestCase
{
    use ChecksContributions, FakesKnowledgeAi, ReadsMail, RefreshDatabase;

    private Account $account;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakeKnowledgeAi();
        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();
    }

    public function test_approving_a_new_statement_makes_its_fact_count(): void
    {
        [$email, $statement, $proposed] = $this->waiting();

        $run = $this->runOf($email);
        $seen = $this->checkPage($this->admin, $run)['seen'];

        $this->actingAs($this->admin)
            ->post(route('knowledge.contributions.approve', $run), ['seen' => $seen])
            ->assertRedirect(route('knowledge.contributions.show', $run))
            ->assertInertiaFlash('toast.message', 'Goedgekeurd: 1 feit staat nu in de kennisbank.');

        $statement->refresh();
        $this->assertSame(FactStatus::Supplementary, $proposed->refresh()->status);
        // One more thing the knowledge base is about.
        KnowledgeProfiler::assertPrompted(fn (AgentPrompt $prompt) => str_contains($prompt->prompt, $proposed->statement));
        $this->assertSame(StatementReviewStatus::Approved, $statement->review);
        $this->assertSame($this->admin->id, $statement->reviewed_by_user_id);
        // Nothing else waits: the run is done, and says what came of it.
        $this->assertRun(RunStatus::Done, RunOutcome::Published, $statement);

        // Decided once: a second decision is refused.
        $this->actingAs($this->admin)
            ->post(route('knowledge.contributions.reject', $run), ['seen' => $seen])
            ->assertSessionHasErrors('seen');
    }

    public function test_approving_a_conflict_replaces_the_fact_it_contradicts(): void
    {
        $old = Tenancy::for($this->account, fn () => KnowledgeFact::factory()->create(['statement' => 'Medewerkers hebben recht op 25 vakantiedagen.']));
        [$email, $statement] = $this->waiting([
            'verdict' => StatementVerdict::Conflict,
            'statement' => 'Medewerkers hebben recht op 30 vakantiedagen.',
            'fact_id' => null,
            'existing_fact_id' => $old->id,
            'existing_statement' => $old->statement,
            'holds' => 'new',
        ]);

        // Howy's suggestion, approved as it is.
        $this->approveOnPage($this->admin, $this->runOf($email))->assertSessionHasNoErrors();

        $new = Tenancy::for($this->account, fn () => KnowledgeFact::query()->where('source_type', 'email')->sole());
        $this->assertSame('Medewerkers hebben recht op 30 vakantiedagen.', $new->statement);
        $this->assertSame(FactStatus::Supplementary, $new->status);
        $this->assertSame($new->id, $statement->refresh()->fact_id);

        $old->refresh();
        $this->assertSame(FactStatus::Expired, $old->status);
        $this->assertSame($new->id, $old->superseded_by_id);
        $this->assertNotNull($old->valid_until);
    }

    public function test_rejecting_keeps_it_out_of_the_knowledge_base(): void
    {
        [$email, $statement, $proposed] = $this->waiting();

        $this->rejectOnPage($this->admin, $this->runOf($email))->assertSessionHasNoErrors();

        $this->assertFalse(Tenancy::for($this->account, fn () => KnowledgeFact::query()->whereKey($proposed->id)->exists()));
        $statement->refresh();
        $this->assertSame(StatementReviewStatus::Rejected, $statement->review);
        $this->assertNull($statement->fact_id);
        $this->assertRun(RunStatus::Done, RunOutcome::Rejected, $statement);
    }

    public function test_only_an_admin_of_the_account_decides(): void
    {
        [$email, $statement] = $this->waiting();

        $run = $this->runOf($email);
        $seen = $this->checkPage($this->admin, $run)['seen'];

        $member = User::factory()->withAccount($this->account, isAdmin: false)->create();
        $this->actingAs($member)
            ->post(route('knowledge.contributions.approve', $run), ['seen' => $seen])
            ->assertForbidden();

        $outsider = User::factory()->withAccount()->create();
        $this->actingAs($outsider)
            ->post(route('knowledge.contributions.approve', $run), ['seen' => $seen])
            ->assertNotFound();

        $this->assertTrue($statement->refresh()->isPending());
    }

    public function test_a_statement_of_another_mail_is_not_found(): void
    {
        [, $statement] = $this->waiting();
        [$other] = $this->waiting();

        $this->chooseOnPage($this->admin, $this->runOf($other), ["s{$statement->id}" => 'omit'])->assertSessionHasErrors('choices');

        $this->approveOnPage($this->admin, $this->runOf($other))->assertSessionHasNoErrors();
        $this->assertTrue($statement->refresh()->isPending());
        $this->assertNull($statement->choice);
    }

    private function assertRun(RunStatus $status, RunOutcome $outcome, Statement $statement): void
    {
        Tenancy::for($this->account, function () use ($status, $outcome, $statement): void {
            foreach ([$statement->run->refresh(), $statement->run->parent?->refresh()] as $run) {
                $this->assertSame($status, $run?->status);
                $this->assertSame($outcome, $run?->outcome);
            }
        });
    }

    /**
     * A mail with one statement waiting for review, and its proposed fact.
     *
     * @param  array<string, mixed>  $statement
     * @return array{0: Email, 1: Statement, 2: KnowledgeFact|null}
     */
    private function waiting(array $statement = []): array
    {
        return Tenancy::for($this->account, function () use ($statement): array {
            $email = Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id, 'received_at' => now()->subDay()]);
            $text = $statement['statement'] ?? 'Het kantoor is op 5 december gesloten.';

            $fact = array_key_exists('fact_id', $statement) ? null : KnowledgeFact::factory()->create([
                'section_id' => null,
                'source_type' => 'email',
                'source_id' => $email->id,
                'document_id' => null,
                'document_version_id' => null,
                'statement' => $text,
                'status' => FactStatus::Proposed,
            ]);

            $read = $this->mailRead($email, RunOutcome::Added, statements: [[
                'statement' => $text,
                'fact_id' => $fact?->id,
                ...$statement,
            ]]);

            return [$email, $read->statementModels[0], $fact];
        });
    }
}
