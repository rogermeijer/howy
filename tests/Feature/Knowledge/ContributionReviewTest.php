<?php

namespace Tests\Feature\Knowledge;

use App\Enums\AttachmentDecision;
use App\Enums\FactSourceKind;
use App\Enums\FactStatus;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunStepType;
use App\Enums\RunTrigger;
use App\Enums\SourceKind;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\Document;
use App\Models\DocumentSection;
use App\Models\DocumentSource;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\EmailAttachment;
use App\Models\KnowledgeChunk;
use App\Models\KnowledgeFact;
use App\Models\Mailbox;
use App\Models\Run;
use App\Models\Statement;
use App\Models\User;
use App\Services\Knowledge\Facts\FactWriter;
use App\Services\Knowledge\Review\DocumentReview;
use App\Services\Runs\DocumentRuns;
use App\Services\Runs\RunLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use RuntimeException;
use Tests\Concerns\ChecksContributions;
use Tests\Concerns\FakesKnowledgeAi;
use Tests\Concerns\ReadsMail;
use Tests\TestCase;

/**
 * What one mail brought, text and documents, is checked on one page and
 * approved with one button: what Howy suggests, unless someone chose
 * otherwise.
 */
class ContributionReviewTest extends TestCase
{
    use ChecksContributions, FakesKnowledgeAi, ReadsMail, RefreshDatabase;

    private const string ROOM = 'De opbouw start op 18 augustus.';

    private const string RIGGING = 'Rigwerk verzorgt de rigging.';

    private Account $account;

    private User $admin;

    private Email $email;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('knowledge');
        Queue::fake();
        $this->fakeKnowledgeAi();

        $this->account = Account::factory()->create(['locale' => 'nl']);
        $this->admin = User::factory()->withAccount($this->account)->create();
        $this->email = Tenancy::for($this->account, fn () => Email::factory()->create(['mailbox_id' => Mailbox::factory()->create()->id, 'received_at' => now()->subDay()]));
    }

    public function test_one_button_lets_in_the_mail_and_its_documents(): void
    {
        $this->mailSays([self::RIGGING]);
        [$version, [$fact]] = $this->documentSays(['Alle leveranciers melden zich bij gate 4.']);

        $this->actingAs($this->admin)
            ->get(route('knowledge.contributions.show', $this->runOf($this->email)))
            ->assertInertia(fn (Assert $page) => $page
                ->where('contribution.mail.emailId', $this->email->id)
                ->where('contribution.text.facts.0.statement', self::RIGGING)
                ->where('contribution.documents.0.versionId', $version->id)
                ->where('contribution.documents.0.groups.0.facts.0.statement', $fact->statement)
                ->where('contribution.counts.in', 2)
                ->where('contribution.counts.open', 0));

        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($version, $fact): void {
            $this->assertSame(StatementReviewStatus::Approved, Statement::query()->sole()->review);
            $this->assertNotNull($version->refresh()->approved_at);
            $this->assertNotSame(FactStatus::Proposed, $fact->refresh()->status);
            $this->assertSame(0, KnowledgeFact::query()->where('status', FactStatus::Proposed)->count());
            $this->assertSame(RunStatus::Done, $this->email->readRun()->sole()->status);
        });

        // Afterwards the same page says what was decided.
        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertFalse($page['waits']);
        $this->assertSame($this->admin->name, $page['decided'][0]['by']);
    }

    public function test_what_howy_suggests_to_leave_out_stays_out_unless_someone_puts_it_back(): void
    {
        $this->mailSays([self::RIGGING, ['statement' => 'De parkeerplaats is vrijdag dicht.', 'flag' => 'Het geldt één dag.']]);

        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertSame('omit', $page['text']['facts'][1]['suggestion']);
        $this->assertTrue($page['text']['facts'][1]['leftOut']);
        $this->assertSame('Het geldt één dag.', $page['text']['facts'][1]['reason']);

        $this->chooseOnPage($this->admin, $this->runOf($this->email), [$page['text']['facts'][0]['key'] => 'omit', $page['text']['facts'][1]['key'] => 'add']);
        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, fn () => $this->assertSame(['De parkeerplaats is vrijdag dicht.'], KnowledgeFact::query()->pluck('statement')->all()));
    }

    public function test_a_suggested_side_of_a_conflict_is_taken_and_can_be_flipped(): void
    {
        $known = $this->known('De opbouw start op 16 augustus.');
        $this->mailSays([['statement' => self::ROOM, 'verdict' => StatementVerdict::Conflict, 'existing_fact_id' => $known->id, 'existing_statement' => $known->statement, 'holds' => 'known']]);

        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertSame('keep', $page['conflicts'][0]['suggestion']);
        $this->assertSame(0, $page['counts']['in']);

        $this->chooseOnPage($this->admin, $this->runOf($this->email), ["k{$known->id}" => 'new'])->assertSessionHasNoErrors();
        $this->assertSame(1, $this->checkPage($this->admin, $this->runOf($this->email))['counts']['replaced']);
        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();

        $this->assertSame(FactStatus::Expired, Tenancy::for($this->account, fn () => $known->refresh()->status));
    }

    public function test_a_suggested_known_fact_stays(): void
    {
        $known = $this->known('De opbouw start op 16 augustus.');
        $this->mailSays([['statement' => self::ROOM, 'verdict' => StatementVerdict::Conflict, 'existing_fact_id' => $known->id, 'existing_statement' => $known->statement, 'holds' => 'known']]);

        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($known): void {
            $this->assertSame(FactStatus::Core, $known->refresh()->status);
            $this->assertSame(StatementReviewStatus::Rejected, Statement::query()->sole()->review);
        });
    }

    public function test_without_a_suggestion_someone_has_to_choose(): void
    {
        $known = $this->known('De opbouw start op 16 augustus.');
        $this->mailSays([['statement' => self::ROOM, 'verdict' => StatementVerdict::Conflict, 'existing_fact_id' => $known->id, 'existing_statement' => $known->statement], self::RIGGING]);

        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasErrors('open');

        // Nothing of it, also not what could have gone in.
        Tenancy::for($this->account, fn () => $this->assertSame(2, Statement::query()->where('review', StatementReviewStatus::Pending)->count()));
    }

    public function test_the_mail_and_a_document_against_one_known_fact_are_one_choice(): void
    {
        $known = $this->known('De opbouw start op 16 augustus.');
        $this->mailSays([['statement' => self::ROOM, 'verdict' => StatementVerdict::Conflict, 'existing_fact_id' => $known->id, 'existing_statement' => $known->statement, 'holds' => 'new']]);
        [, [$fact]] = $this->documentSays([self::ROOM], ['review_verdict' => 'conflict', 'related_fact_id' => $known->id, 'review_holds' => 'new']);

        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertCount(1, $page['conflicts']);
        $this->assertCount(2, $page['conflicts'][0]['claims']);

        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();

        // Said twice in the same words: one fact with two sources.
        Tenancy::for($this->account, function () use ($known, $fact): void {
            $new = KnowledgeFact::query()->where('statement', self::ROOM)->sole();
            $this->assertSame($new->id, $known->refresh()->superseded_by_id);
            $this->assertNull(KnowledgeFact::query()->find($fact->id));
            $this->assertEqualsCanonicalizing([FactSourceKind::Mail, FactSourceKind::Document], $new->sources()->pluck('kind')->all());
        });
    }

    public function test_the_mail_against_its_own_document_is_one_choice(): void
    {
        [$statement] = $this->mailSays([self::ROOM]);
        [$version, [$fact]] = $this->documentSays(['De opbouw start op 19 augustus.'], ['review_verdict' => 'conflict', 'related_fact_id' => $statement->fact_id, 'review_holds' => 'known']);

        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertCount(1, $page['conflicts']);
        $this->assertSame('De mail', $page['conflicts'][0]['rival']);
        $this->assertSame([], $page['text']['facts']);

        $this->chooseOnPage($this->admin, $this->runOf($this->email), ["k{$statement->fact_id}" => 'new']);
        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($statement, $fact, $version): void {
            $this->assertSame(StatementReviewStatus::Rejected, $statement->refresh()->review);
            $this->assertNotSame(FactStatus::Proposed, $fact->refresh()->status);
            $this->assertNotNull($version->refresh()->approved_at);
        });
    }

    public function test_what_the_document_repeats_is_left_out_of_both(): void
    {
        [$statement] = $this->mailSays([self::RIGGING]);
        [, [$repeat]] = $this->documentSays([self::RIGGING, 'De stroom staat aan de oostzijde.']);
        Tenancy::for($this->account, fn () => $repeat->update(['review_verdict' => 'duplicate', 'related_fact_id' => $statement->fact_id]));

        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertSame(['draaiboek.pdf'], $page['text']['facts'][0]['also']);
        $this->assertSame(2, $page['counts']['in']);

        $this->chooseOnPage($this->admin, $this->runOf($this->email), ["s{$statement->id}" => 'omit']);
        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, fn () => $this->assertSame(['De stroom staat aan de oostzijde.'], KnowledgeFact::query()->pluck('statement')->all()));
    }

    public function test_a_document_left_out_leaves_the_mails_claim_standing(): void
    {
        [$version, [$fact]] = $this->documentSays([self::RIGGING]);
        [$statement] = $this->mailSays([['statement' => self::RIGGING, 'verdict' => StatementVerdict::Duplicate, 'review' => null, 'fact_id' => null, 'existing_fact_id' => $fact->id, 'existing_statement' => $fact->statement]], outcome: RunOutcome::Duplicate);

        // Said by the document: shown once, with both.
        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertSame(['De mail'], $page['documents'][0]['groups'][0]['facts'][0]['also']);

        $this->chooseOnPage($this->admin, $this->runOf($this->email), ["d{$version->id}" => 'omit']);
        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertSame(self::RIGGING, $page['text']['facts'][0]['statement']);
        $this->assertSame(1, $page['counts']['in']);

        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasErrors('confirmed');
        $this->approveOnPage($this->admin, $this->runOf($this->email), ['confirmed' => true])->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($version, $statement): void {
            $this->assertNotNull($version->refresh()->rejected_at);
            $this->assertSame(StatementReviewStatus::Approved, $statement->refresh()->review);
            $this->assertSame(FactStatus::Supplementary, KnowledgeFact::query()->sole()->status);
        });
    }

    public function test_a_section_left_out_is_not_found_either(): void
    {
        [$version, [$fact]] = $this->documentSays([self::RIGGING]);
        $section = Tenancy::for($this->account, fn () => $fact->section);
        $chunk = Tenancy::for($this->account, fn () => KnowledgeChunk::factory()->create(['section_id' => $section?->id, 'is_current' => false]));
        $other = Tenancy::for($this->account, fn () => KnowledgeChunk::factory()->create([
            'section_id' => DocumentSection::factory()->create(['document_id' => $version->document_id, 'document_version_id' => $version->id])->id,
            'is_current' => false,
        ]));

        $this->chooseOnPage($this->admin, $this->runOf($this->email), ["h{$version->id}:{$section?->content_hash}" => 'omit'])->assertSessionHasNoErrors();

        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertTrue($page['documents'][0]['groups'][0]['leftOut']);
        $this->assertSame(0, $page['counts']['in']);

        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($version, $chunk, $other, $section): void {
            $this->assertNotNull($version->refresh()->approved_at);
            $this->assertSame([$section?->content_hash], $version->leftOutHashes());
            $this->assertSame(0, KnowledgeFact::query()->count());
            $this->assertFalse($chunk->refresh()->is_current);
            $this->assertTrue($other->refresh()->is_current);
        });
    }

    public function test_a_section_that_does_not_belong_is_suggested_to_be_left_out(): void
    {
        [$version, [$fact]] = $this->documentSays([self::RIGGING]);
        $hash = Tenancy::for($this->account, fn () => (string) $fact->section?->content_hash);
        Tenancy::for($this->account, fn () => $version->update(['fit' => ['verdict' => 'doubtful', 'reason' => 'Voorwaarden van een ander.', 'sections' => 1, 'unfitting' => 1, 'headings' => [], 'hashes' => [$hash]]]));

        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertSame('omit', $page['documents'][0]['groups'][0]['suggestion']);
        $this->assertTrue($page['documents'][0]['groups'][0]['facts'][0]['forced']);

        $this->chooseOnPage($this->admin, $this->runOf($this->email), ["h{$version->id}:{$hash}" => 'add']);
        $this->assertSame(1, $this->checkPage($this->admin, $this->runOf($this->email))['counts']['in']);
    }

    public function test_only_the_newest_version_of_a_document_can_go_in(): void
    {
        [$old] = $this->documentSays([self::RIGGING]);
        [$new] = $this->documentSays(['Rigwerk doet alleen het dak.'], document: Tenancy::for($this->account, fn () => $old->document), number: 2);

        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertSame([$new->id, $old->id], array_column($page['documents'], 'versionId'));
        $this->assertTrue($page['documents'][1]['forced']);
        $this->assertSame(0, $page['counts']['documentsOut']);

        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($old, $new): void {
            $this->assertNotNull($new->refresh()->approved_at);
            $this->assertNotNull($old->refresh()->rejected_at);
            $this->assertSame(['Rigwerk doet alleen het dak.'], KnowledgeFact::query()->pluck('statement')->all());
        });
    }

    public function test_what_changed_since_it_was_seen_is_not_approved(): void
    {
        [$statement] = $this->mailSays([self::RIGGING]);
        $run = $this->runOf($this->email);
        $seen = $this->checkPage($this->admin, $run)['seen'];

        // Someone else leaves it out meanwhile.
        $this->chooseOnPage($this->admin, $run, ["s{$statement->id}" => 'omit']);

        $this->post(route('knowledge.contributions.approve', $run), ['seen' => $seen])->assertSessionHasErrors('seen');
        $this->post(route('knowledge.contributions.reject', $run), ['seen' => $seen])->assertSessionHasErrors('seen');
        $this->patch(route('knowledge.contributions.choose', $run), ['seen' => $seen, 'choices' => [['key' => "s{$statement->id}", 'choice' => 'add']]])->assertSessionHasErrors('seen');

        $this->assertTrue(Tenancy::for($this->account, fn () => $statement->refresh()->isPending()));
    }

    public function test_a_known_fact_that_changed_is_a_change(): void
    {
        $known = $this->known('De opbouw start op 16 augustus.');
        $this->mailSays([['statement' => self::ROOM, 'verdict' => StatementVerdict::Conflict, 'existing_fact_id' => $known->id, 'existing_statement' => $known->statement, 'holds' => 'new']]);
        $run = $this->runOf($this->email);
        $seen = $this->checkPage($this->admin, $run)['seen'];

        // Another approval replaced it: there is nothing to contradict any more.
        Tenancy::for($this->account, fn () => $known->update(['status' => FactStatus::Expired]));

        $this->post(route('knowledge.contributions.approve', $run), ['seen' => $seen])->assertSessionHasErrors('seen');
        $page = $this->checkPage($this->admin, $run);
        $this->assertSame([], $page['conflicts']);
        $this->assertSame(self::ROOM, $page['text']['facts'][0]['statement']);
    }

    public function test_it_is_all_or_nothing(): void
    {
        [$statement] = $this->mailSays([self::RIGGING]);
        $this->documentSays(['De stroom staat aan de oostzijde.']);
        $this->mock(DocumentReview::class)->shouldReceive('approve')->andThrow(new RuntimeException('Stuk.'));

        $this->withoutExceptionHandling();

        try {
            $this->approveOnPage($this->admin, $this->runOf($this->email));
            $this->fail('It should have thrown.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Stuk.', $exception->getMessage());
        }

        $this->assertTrue(Tenancy::for($this->account, fn () => $statement->refresh()->isPending()));
    }

    public function test_what_is_still_processing_follows_on_the_same_page(): void
    {
        $this->mailSays([self::RIGGING]);
        $version = $this->documentProcessing();

        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertSame('processing', collect($page['brought'])->firstWhere('versionId', $version->id)['state']);
        $this->assertSame([], $page['documents']);

        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();
        $this->assertNull(Tenancy::for($this->account, fn () => $version->refresh()->approved_at));

        Tenancy::for($this->account, function () use ($version): void {
            $run = $version->currentRun()->sole();
            app(RunLedger::class)->wait($run, RunStepType::ConfirmPublish);
            app(RunLedger::class)->complete($run, RunOutcome::Added);
        });

        $page = $this->checkPage($this->admin, $this->runOf($this->email));
        $this->assertTrue($page['waits']);
        $this->assertSame($version->id, $page['documents'][0]['versionId']);
    }

    public function test_keeping_it_all_out(): void
    {
        [$version, [$fact]] = $this->documentSays([self::RIGGING]);
        // Only known from the document, so it would come back by itself.
        $this->mailSays([self::ROOM, ['statement' => self::RIGGING, 'verdict' => StatementVerdict::Duplicate, 'review' => null, 'fact_id' => null, 'existing_fact_id' => $fact->id]]);

        $this->rejectOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($version): void {
            $this->assertNotNull($version->refresh()->rejected_at);
            $this->assertSame(0, KnowledgeFact::query()->count());
            $this->assertSame(0, Statement::query()->where('review', StatementReviewStatus::Pending)->count());
        });
        $this->assertFalse($this->checkPage($this->admin, $this->runOf($this->email))['waits']);
    }

    public function test_what_was_known_only_from_another_contribution_comes_back_when_that_is_turned_down(): void
    {
        $known = $this->known('De opbouw start op 16 augustus.');
        [$version, [$fact, $plain]] = $this->documentSays([self::ROOM, self::RIGGING]);
        Tenancy::for($this->account, fn () => $fact->update(['review_verdict' => 'conflict', 'related_fact_id' => $known->id, 'review_holds' => 'known', 'review_explanation' => 'Een andere datum.']));

        $other = Tenancy::for($this->account, function () use ($fact, $plain): Email {
            $email = Email::factory()->create(['mailbox_id' => $this->email->mailbox_id, 'received_at' => now()]);
            $this->mailRead($email, RunOutcome::Duplicate, statements: array_map(fn (KnowledgeFact $known): array => [
                'statement' => $known->statement, 'verdict' => StatementVerdict::Duplicate, 'review' => null, 'existing_fact_id' => $known->id,
            ], [$fact, $plain]));

            return $email;
        });

        Tenancy::for($this->account, fn () => app(DocumentReview::class)->reject($version, $this->admin));

        // What the document contradicted, the mail contradicts; the rest is new.
        $page = $this->checkPage($this->admin, $this->runOf($other));
        $this->assertTrue($page['waits']);
        $this->assertSame(self::ROOM, $page['conflicts'][0]['claims'][0]['statement']);
        $this->assertSame('keep', $page['conflicts'][0]['suggestion']);
        $this->assertSame([self::RIGGING], array_column($page['text']['facts'], 'statement'));
        $this->assertSame(FactStatus::Proposed, Tenancy::for($this->account, fn () => KnowledgeFact::query()->where('statement', self::RIGGING)->sole()->status));
    }

    public function test_two_claims_that_contradict_each_other_do_not_both_go(): void
    {
        [$first, [$one]] = $this->documentSays(['Crew werkt 10 uur per dag.']);
        $second = Tenancy::for($this->account, fn () => DocumentVersion::factory()->awaitingReview()->create());
        $two = Tenancy::for($this->account, fn () => KnowledgeFact::factory()->create([
            'section_id' => DocumentSection::factory()->create(['document_id' => $second->document_id, 'document_version_id' => $second->id])->id,
            'statement' => 'Crew werkt 12 uur per dag.', 'status' => FactStatus::Proposed, 'review_verdict' => 'conflict', 'related_fact_id' => $one->id, 'review_holds' => 'new',
        ]));
        Tenancy::for($this->account, fn () => $one->update(['review_verdict' => 'conflict', 'related_fact_id' => $two->id, 'review_holds' => 'new']));

        $this->approveOnPage($this->admin, $this->runOf($this->email))->assertSessionHasNoErrors();
        $this->assertSame(FactStatus::Expired, Tenancy::for($this->account, fn () => $two->refresh()->status));

        // Replaced before it was decided on: it does not replace what won.
        $this->approveOnPage($this->admin, $this->runOf($second))->assertSessionHasNoErrors();

        Tenancy::for($this->account, function () use ($one, $two): void {
            $this->assertNotSame(FactStatus::Expired, $one->refresh()->status);
            $this->assertSame(FactStatus::Expired, $two->refresh()->status);
        });
    }

    public function test_any_run_of_it_leads_to_its_page(): void
    {
        $this->mailSays([self::RIGGING]);
        [$version] = $this->documentSays([self::ROOM]);
        $root = $this->runOf($this->email);

        foreach (Tenancy::for($this->account, fn () => [$version->currentRun()->sole()->id, $this->email->learnRun()->sole()->id]) as $id) {
            $this->actingAs($this->admin)->get(route('knowledge.contributions.show', $id))->assertRedirect(route('knowledge.contributions.show', $root));
        }

        // Read again: the earlier reading leads to the new one, and what it
        // proposed is still there to decide on.
        $again = Tenancy::for($this->account, function () use ($root): Run {
            app(RunLedger::class)->supersede($root);

            return Run::factory()->reading($this->email)->done()->create(['previous_run_id' => $root->id]);
        });

        $this->get(route('knowledge.contributions.show', $root))->assertRedirect(route('knowledge.contributions.show', $again));
        $this->assertSame(self::RIGGING, $this->checkPage($this->admin, $again)['text']['facts'][0]['statement']);
    }

    public function test_members_read_it_and_do_not_decide(): void
    {
        [$statement] = $this->mailSays([self::RIGGING]);
        $member = User::factory()->withAccount($this->account, isAdmin: false)->create();

        $this->actingAs($member)
            ->get(route('knowledge.contributions.show', $this->runOf($this->email)))
            ->assertInertia(fn (Assert $page) => $page
                ->where('canManage', false)
                ->where('contribution.text.facts.0.statement', self::RIGGING));

        $this->chooseOnPage($member, $this->runOf($this->email), ["s{$statement->id}" => 'omit'])->assertForbidden();
        $this->approveOnPage($member, $this->runOf($this->email))->assertForbidden();
        $this->rejectOnPage($member, $this->runOf($this->email))->assertForbidden();
    }

    public function test_it_says_where_every_attachment_stands(): void
    {
        $this->mailSays([self::RIGGING]);

        [$elsewhere, $known] = Tenancy::for($this->account, function (): array {
            $elsewhere = DocumentVersion::factory()->awaitingReview()->create();
            $known = Document::factory()->withVersion()->create()->currentVersion;
            $file = fn (string $name): array => ['filename' => $name, 'mime_type' => 'application/pdf', 'size' => 1000, 'attachment_id' => $name, 'part_id' => '1'];

            $this->email->forceFill(['attachments' => [$file('begroting.pdf'), $file('handboek.pdf'), $file('factuur.pdf')]])->save();
            EmailAttachment::factory()->for($this->email)->create(['position' => 0, 'decision' => AttachmentDecision::Known, 'document_version_id' => $elsewhere->id]);
            EmailAttachment::factory()->for($this->email)->create(['position' => 1, 'decision' => AttachmentDecision::Known, 'document_version_id' => $known?->id]);
            EmailAttachment::factory()->for($this->email)->create(['position' => 2, 'decision' => AttachmentDecision::Ignored, 'reason' => 'Een factuur.', 'document_version_id' => null]);

            return [$elsewhere, $known];
        });

        $brought = collect($this->checkPage($this->admin, $this->runOf($this->email))['brought'])->where('kind', 'attachment')->keyBy('title');

        // It stays where it waits already.
        $this->assertSame('elsewhere', $brought['begroting.pdf']['state']);
        $this->assertSame($this->runOf($elsewhere)->id, $brought['begroting.pdf']['elsewhere']['runId']);
        $this->assertSame('known', $brought['handboek.pdf']['state']);
        $this->assertSame($known?->document_id, $brought['handboek.pdf']['documentId']);
        $this->assertSame('left_out', $brought['factuur.pdf']['state']);
        $this->assertSame('Een factuur.', $brought['factuur.pdf']['reason']);
        $this->assertTrue($brought['factuur.pdf']['canAdd']);
    }

    public function test_a_file_added_by_hand_to_a_mail_that_was_not_read_shows_that_mail(): void
    {
        [$version] = Tenancy::for($this->account, function (): array {
            $version = DocumentVersion::factory()->awaitingReview()->create();
            $version->currentRun()->sole()->update(['trigger' => RunTrigger::Attachment]);
            DocumentSource::query()->create(['document_id' => $version->document_id, 'document_version_id' => $version->id, 'kind' => SourceKind::Mail, 'email_id' => $this->email->id, 'filename' => 'bijlage.pdf']);

            return [$version];
        });

        $page = $this->checkPage($this->admin, $this->runOf($version));
        $this->assertSame($this->email->id, $page['mail']['emailId']);
        $this->assertSame($version->id, $page['documents'][0]['versionId']);
    }

    public function test_one_that_could_not_be_processed_can_be_left_out(): void
    {
        $this->mailSays([self::RIGGING]);
        $version = $this->documentProcessing();
        Tenancy::for($this->account, fn () => app(RunLedger::class)->fail($version->currentRun()->sole(), 'Beveiligd.'));

        $item = collect($this->checkPage($this->admin, $this->runOf($this->email))['brought'])->firstWhere('versionId', $version->id);
        $this->assertSame('failed', $item['state']);
        $this->assertSame('Beveiligd.', $item['reason']);

        $this->actingAs($this->admin)
            ->post(route('knowledge.documents.versions.reject', [$version->document_id, $version->id]))
            ->assertRedirect();
        $this->assertNotNull(Tenancy::for($this->account, fn () => $version->refresh()->rejected_at));
    }

    public function test_processing_again_is_chosen_about_anew(): void
    {
        [$version, [$fact]] = $this->documentSays([self::RIGGING]);
        $hash = Tenancy::for($this->account, fn () => (string) $fact->section?->content_hash);
        $this->chooseOnPage($this->admin, $this->runOf($this->email), ["d{$version->id}" => 'omit', "h{$version->id}:{$hash}" => 'omit']);

        Tenancy::for($this->account, function () use ($version): void {
            $this->assertSame('omit', $version->refresh()->review_choice);
            $this->assertNotSame([], $version->leftOutHashes());

            app(DocumentRuns::class)->start($version, RunTrigger::Manual);

            $this->assertNull($version->refresh()->review_choice);
            $this->assertSame([], $version->leftOutHashes());
        });
    }

    /**
     * @param  list<string|array<string, mixed>>  $statements
     * @return list<Statement>
     */
    private function mailSays(array $statements, RunOutcome $outcome = RunOutcome::Added): array
    {
        return Tenancy::for($this->account, function () use ($statements, $outcome): array {
            $documents = Run::query()->whereNotNull('document_version_id')->get();
            Run::query()->where('email_id', $this->email->id)->update(['superseded_at' => now()]);

            $read = $this->mailRead($this->email, $outcome, statements: array_map(function (string|array $statement): array {
                $statement = is_string($statement) ? ['statement' => $statement] : $statement;
                $new = ($statement['verdict'] ?? StatementVerdict::New) === StatementVerdict::New;

                return [
                    'content_hash' => FactWriter::hash($statement['statement']),
                    'fact_id' => $new ? KnowledgeFact::factory()->create([
                        'section_id' => null, 'source_type' => 'email', 'source_id' => $this->email->id, 'document_id' => null, 'document_version_id' => null,
                        'statement' => $statement['statement'], 'content_hash' => FactWriter::hash($statement['statement']), 'status' => FactStatus::Proposed,
                    ])->id : null,
                    ...$statement,
                ];
            }, $statements));

            $root = $this->email->readRun()->sole();
            Run::query()->whereKey($documents->modelKeys())->update(['parent_id' => $root->id, 'root_id' => $root->id]);

            return array_values($read->statementModels);
        });
    }

    /**
     * A document the mail brought, that waits, with a fact per sentence.
     *
     * @param  list<string>  $statements
     * @param  array<string, mixed>  $attributes
     * @return array{0: DocumentVersion, 1: list<KnowledgeFact>}
     */
    private function documentSays(array $statements, array $attributes = [], ?Document $document = null, int $number = 1): array
    {
        return Tenancy::for($this->account, function () use ($statements, $attributes, $document, $number): array {
            $root = $this->email->readRun()->first() ?? Run::factory()->reading($this->email)->done()->create();
            $version = DocumentVersion::factory()->awaitingReview()->create([
                'original_filename' => 'draaiboek.pdf',
                'version_number' => $number,
                ...($document === null ? [] : ['document_id' => $document->id]),
            ]);
            $version->currentRun()->sole()->update(['parent_id' => $root->id, 'root_id' => $root->id]);
            $section = DocumentSection::factory()->create(['document_id' => $version->document_id, 'document_version_id' => $version->id]);

            return [$version, array_map(fn (string $statement): KnowledgeFact => KnowledgeFact::factory()->create([
                'section_id' => $section->id,
                'statement' => $statement,
                'content_hash' => FactWriter::hash($statement),
                'status' => FactStatus::Proposed,
                'review_verdict' => 'new',
                ...$attributes,
            ]), $statements)];
        });
    }

    private function documentProcessing(): DocumentVersion
    {
        return Tenancy::for($this->account, function (): DocumentVersion {
            $root = $this->email->readRun()->sole();
            $version = DocumentVersion::factory()->create(['approved_at' => null]);
            Run::factory()->learning($version)->create(['status' => RunStatus::Running, 'parent_id' => $root->id, 'root_id' => $root->id]);

            return $version;
        });
    }

    private function known(string $statement): KnowledgeFact
    {
        return Tenancy::for($this->account, function () use ($statement): KnowledgeFact {
            $document = Document::factory()->withVersion()->create(['title' => 'Planning']);
            $section = DocumentSection::factory()->create(['document_id' => $document->id, 'document_version_id' => $document->current_version_id]);

            return KnowledgeFact::factory()->create(['section_id' => $section->id, 'statement' => $statement, 'content_hash' => FactWriter::hash($statement)]);
        });
    }
}
