<?php

namespace Tests\Feature\Knowledge;

use App\Enums\RunOutcome;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Mailbox;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\ReadsMail;
use Tests\TestCase;

/**
 * Another account's waiting documents and mail are neither listed nor
 * counted in the approvals.
 */
class ApprovalsIsolationTest extends TestCase
{
    use ReadsMail, RefreshDatabase;

    public function test_only_our_own_waiting_material_is_listed_and_counted(): void
    {
        $ours = Account::factory()->create();
        $theirs = Account::factory()->create();
        $admin = User::factory()->withAccount($ours)->create();

        $mine = Tenancy::for($ours, fn () => DocumentVersion::factory()->awaitingReview()->create());

        Tenancy::for($theirs, function (): void {
            DocumentVersion::factory()->count(2)->awaitingReview()->create();
            $email = Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id]);
            $this->mailRead($email, RunOutcome::Added, statements: [['statement' => 'Iets van hen.']]);
        });

        $this->actingAs($admin)
            ->get(route('knowledge.approvals'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('contributions', 1)
                ->where('contributions.0.runId', Tenancy::for($ours, fn () => $mine->currentRun()->value('id')))
                ->where('contributions.0.statements', 0)
                ->where('knowledge.awaitingApproval', 1));
    }
}
