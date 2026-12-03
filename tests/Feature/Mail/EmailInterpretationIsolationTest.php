<?php

namespace Tests\Feature\Mail;

use App\Enums\EmailIntent;
use App\Enums\OutboundMailKind;
use App\Enums\OutboundMailStatus;
use App\Enums\OutboundSkipReason;
use App\Enums\RunOutcome;
use App\Enums\StatementVerdict;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Answer;
use App\Models\Email;
use App\Models\EmailReading;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\OutboundMail;
use App\Models\Run;
use App\Models\RunStep;
use App\Models\Statement;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\ReadsMail;
use Tests\TestCase;

class EmailInterpretationIsolationTest extends TestCase
{
    use ReadsMail, RefreshDatabase;

    public function test_the_inbox_and_the_thread_show_how_a_mail_was_read(): void
    {
        $account = Account::factory()->create();
        $user = User::factory()->withAccount($account)->create();

        $email = Tenancy::for($account, function () {
            $email = Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id]);
            $gone = KnowledgeFact::factory()->create();
            $this->mailRead($email, RunOutcome::Conflict, EmailIntent::Information, summary: 'Nieuwe verlofregel.', statements: [[
                'statement' => 'Medewerkers hebben recht op 30 vakantiedagen.',
                'subject' => 'verlof',
                'verdict' => StatementVerdict::Conflict,
                'existing_fact_id' => $gone->id,
                'existing_statement' => 'Medewerkers hebben recht op 25 vakantiedagen.',
                'explanation' => '25 tegen 30.',
            ]]);
            $gone->delete();

            OutboundMail::factory()->create([
                'mailbox_id' => $email->mailbox_id,
                'email_id' => $email->id,
                'run_id' => $email->learnRun?->id,
                'kind' => OutboundMailKind::Conflict,
                'status' => OutboundMailStatus::Skipped,
                'skip_reason' => OutboundSkipReason::NotAllowed,
                'text' => 'Dank voor de informatie.',
            ]);

            return $email;
        });

        $this->actingAs($user)
            ->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conversations.data.0.interpretation.status', 'action_required')
                ->where('conversations.data.0.interpretation.outcome', 'conflict'));

        $this->actingAs($user)
            ->get(route('emails.show', $email))
            ->assertInertia(fn (Assert $page) => $page
                ->where('messages.0.runs.0.details.reading.intent', 'information')
                ->where('messages.0.runs.0.details.reading.summary', 'Nieuwe verlofregel.')
                ->where('messages.0.runs.1.details.statements.0.verdict', 'conflict')
                // The fact it was compared with is gone: no source, no error.
                ->where('messages.0.runs.1.details.statements.0.existingSource', null)
                ->where('messages.0.runs.1.details.reply.status', 'blocked')
                ->where('messages.0.runs.1.details.reply.text', 'Dank voor de informatie.'));
    }

    public function test_another_accounts_interpretations_stay_invisible(): void
    {
        $ours = Account::factory()->create();
        $theirs = Account::factory()->create();
        $user = User::factory()->withAccount($ours)->create();

        $email = Tenancy::for($theirs, function () {
            $email = Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id]);
            $this->mailRead($email, summary: 'Van een ander account.', answer: [], statements: [['statement' => 'Iets van hen.']]);

            return $email;
        });

        Tenancy::for($ours, function () use ($email): void {
            foreach ([Run::class, RunStep::class, EmailReading::class, Answer::class, Statement::class] as $model) {
                $this->assertSame(0, $model::query()->count(), $model);
            }

            $this->assertNull(Run::query()->where('email_id', $email->id)->first());
        });

        $this->actingAs($user)->get(route('emails.show', $email))->assertNotFound();
        $this->actingAs($user)
            ->get(route('inbox'))
            ->assertInertia(fn (Assert $page) => $page->has('conversations.data', 0));
    }

    public function test_a_run_takes_its_account_from_the_context(): void
    {
        $account = Account::factory()->create();

        $run = Tenancy::for($account, fn () => Run::factory()->create());

        $this->assertSame($account->id, $run->account_id);
    }
}
