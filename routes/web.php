<?php

use App\Http\Controllers\AccountSwitcherController;
use App\Http\Controllers\Auth\RegistrationCodeController;
use App\Http\Controllers\BetaAccessRequestController;
use App\Http\Controllers\Colleagues\ColleagueController;
use App\Http\Controllers\Colleagues\SentMailController;
use App\Http\Controllers\CurrentAccountController;
use App\Http\Controllers\EmailAttachmentController;
use App\Http\Controllers\EmailController;
use App\Http\Controllers\EmailStatementController;
use App\Http\Controllers\InboxController;
use App\Http\Controllers\InboxRunController;
use App\Http\Controllers\Knowledge\ApprovalController;
use App\Http\Controllers\Knowledge\ContributionController;
use App\Http\Controllers\Knowledge\DocumentController;
use App\Http\Controllers\Knowledge\DocumentFactSourceController;
use App\Http\Controllers\Knowledge\DocumentInspectorController;
use App\Http\Controllers\Knowledge\DocumentReviewController;
use App\Http\Controllers\Knowledge\DocumentVersionController;
use App\Http\Controllers\Knowledge\EntityController;
use App\Http\Controllers\Knowledge\EntityIdentifierController;
use App\Http\Controllers\Knowledge\EntityLinkController;
use App\Http\Controllers\Knowledge\EntityRelationController;
use App\Http\Controllers\Knowledge\IgnoredKnowledgeController;
use App\Http\Controllers\Knowledge\KnowledgeController;
use App\Http\Controllers\Knowledge\KnowledgeSearchController;
use App\Http\Controllers\Knowledge\KnowledgeTopicController;
use App\Http\Controllers\Knowledge\LinkRunController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MailLinks\MailLinkController;
use App\Http\Controllers\MailLinks\RateAnswerController;
use App\Http\Controllers\MailLinks\ReviewContributionController;
use App\Http\Controllers\MailLinks\UnsubscribeController;
use App\Http\Controllers\SetupController;
use App\Http\Controllers\Webhooks\GmailWebhookController;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

// Valet serves `.webmanifest` as application/octet-stream; Chrome rejects that MIME type.
Route::get('site.webmanifest', function () {
    return response(
        File::get(resource_path('site.webmanifest')),
        headers: ['Content-Type' => 'application/manifest+json; charset=UTF-8'],
    );
})->name('site.webmanifest');

Route::inertia('/', 'welcome')->name('home');

Route::inertia('privacy-policy', 'legal/privacy-policy')->name('privacy-policy');
Route::inertia('terms-of-service', 'legal/terms-of-service')->name('terms-of-service');

// Deliberately public: the language switcher has to work on the marketing and
// auth screens, before there is an account to store the choice against.
Route::put('locale', [LocaleController::class, 'update'])->name('locale.update');

// Private beta: anyone can ask for an invite, and registration starts with a code.
Route::post('beta-access', [BetaAccessRequestController::class, 'store'])
    ->middleware('throttle:5,1')
    ->name('beta-access.store');

Route::middleware('guest')->group(function () {
    Route::post('register/code', [RegistrationCodeController::class, 'store'])
        ->middleware('throttle:10,1')
        ->name('register.code.store');
    Route::delete('register/code', [RegistrationCodeController::class, 'destroy'])
        ->name('register.code.destroy');
    // The link in an invite mail.
    Route::get('register/invite/{code}', [RegistrationCodeController::class, 'show'])
        ->middleware('throttle:10,1')
        ->name('register.invite');
});

// Setup, once email is verified. Only for administrators: they are the ones
// sent here, and the only ones who can save what it asks.
Route::middleware(['auth', 'verified', 'tenant', 'account.admin'])->prefix('setup')->name('setup.')->group(function () {
    Route::get('/', [SetupController::class, 'start'])->name('start');
    Route::get('workspace', [SetupController::class, 'workspace'])->name('workspace');
    Route::patch('workspace', [SetupController::class, 'updateWorkspace'])->name('workspace.update');
    Route::get('knowledge', [SetupController::class, 'knowledge'])->name('knowledge');
    Route::patch('knowledge', [SetupController::class, 'updateKnowledge'])->name('knowledge.update');
    Route::get('mailbox', [SetupController::class, 'mailbox'])->name('mailbox');
    Route::post('finish', [SetupController::class, 'finish'])->name('finish');
    Route::get('done', [SetupController::class, 'done'])->name('done');
});

// set-up sends the administrators of an account that is not set up yet to
// setup first. Settings stay reachable without it: connecting Gmail comes
// back there.
Route::middleware(['auth', 'verified', 'tenant', 'set-up'])->group(function () {
    Route::get('dashboard', [InboxController::class, 'index'])->name('dashboard');
    Route::get('inbox', [InboxController::class, 'index'])->name('inbox');

    Route::get('emails/{email}', [EmailController::class, 'show'])->name('emails.show');
    Route::get('emails/{email}/attachments/{attachment}', [EmailAttachmentController::class, 'show'])
        ->whereNumber('attachment')
        ->name('emails.attachments.show');

    // What a sender asked to change, and attachments that were left out: its
    // admins deal with them, from the check page (knowledge.contributions.show).
    Route::middleware('account.admin')->group(function () {
        Route::post('emails/{email}/statements/{statement}/handled', [EmailStatementController::class, 'handled'])
            ->scopeBindings()
            ->name('emails.statements.handled');
        Route::post('emails/{email}/attachments/{attachment}', [EmailAttachmentController::class, 'store'])
            ->whereNumber('attachment')
            ->name('emails.attachments.store');
    });

    // A conversation that is not a thread: a document, finding what is known,
    // a correction. Everyone reads; running again is for admins.
    Route::get('inbox/runs/{run}', [InboxRunController::class, 'show'])->whereNumber('run')->name('inbox.runs.show');
    Route::post('inbox/runs/{run}/rerun', [InboxRunController::class, 'rerun'])->whereNumber('run')->middleware('account.admin')->name('inbox.runs.rerun');

    // Activity is part of the inbox now; old links still lead there.
    Route::redirect('activity', '/inbox');
    Route::get('activity/{run}', fn (int $run) => to_route('inbox.runs.show', $run))->whereNumber('run');

    // The people who mail Howy: what it may do with their mail, where their
    // Howy mails stand, and what they did. Admins only.
    Route::middleware('account.admin')->prefix('colleagues')->name('colleagues.')->group(function () {
        Route::get('/', [ColleagueController::class, 'index'])->name('index');
        Route::post('/', [ColleagueController::class, 'store'])->name('store');
        // Every mail Howy sent from the account's mailboxes: the mail log.
        Route::get('sent', [SentMailController::class, 'index'])->name('sent');
        Route::get('sent/{outboundMail}/mail', [SentMailController::class, 'mail'])->name('sent.mail');
        Route::post('sent/{outboundMail}/resend', [SentMailController::class, 'resend'])->name('sent.resend');
        Route::get('{colleague}', [ColleagueController::class, 'show'])->whereNumber('colleague')->name('show');
        Route::patch('{colleague}', [ColleagueController::class, 'update'])->whereNumber('colleague')->name('update');
        Route::put('{colleague}/mailboxes/{mailbox}', [ColleagueController::class, 'updateAccess'])->whereNumber('colleague')->name('access.update');
        Route::post('{colleague}/welcome', [ColleagueController::class, 'welcome'])->whereNumber('colleague')->name('welcome');
    });

    Route::get('knowledge', [KnowledgeController::class, 'index'])->name('knowledge');

    Route::prefix('knowledge')->name('knowledge.')->group(function () {
        Route::get('search', [KnowledgeSearchController::class, 'index'])->name('search');
        Route::get('folders', [KnowledgeTopicController::class, 'index'])->name('topics.index');
        Route::get('folders/{topic}', [KnowledgeTopicController::class, 'show'])->name('topics.show');
        Route::get('documents', [DocumentController::class, 'index'])->name('documents.index');
        Route::get('documents/{document}', [DocumentInspectorController::class, 'show'])->name('documents.show');
        Route::get('documents/{document}/facts/{fact}/source', DocumentFactSourceController::class)->name('documents.facts.source');
        Route::get('documents/{document}/versions/{version}/file', [DocumentVersionController::class, 'file'])
            ->scopeBindings()
            ->name('documents.versions.file');
        // What one mail or upload brought, checked on one page.
        Route::get('approvals/{run}', [ContributionController::class, 'show'])->whereNumber('run')->name('contributions.show');

        // Clients, projects and whatever else knowledge is about.
        Route::get('entities', [EntityController::class, 'index'])->name('entities.index');
        Route::get('entities/lookup', [EntityController::class, 'lookup'])->name('entities.lookup');
        Route::get('entities/{entity}', [EntityController::class, 'show'])->whereNumber('entity')->name('entities.show');

        // Everyone in the account reads the knowledge base; its admins curate it.
        Route::middleware('account.admin')->group(function () {
            // Everything that waits for approval, documents and mail alike.
            Route::get('approvals', [ApprovalController::class, 'index'])->name('approvals');
            Route::patch('approvals/{run}/choices', [ContributionController::class, 'choose'])->whereNumber('run')->name('contributions.choose');
            Route::patch('approvals/{run}/mentions/{mention}', [ContributionController::class, 'answer'])->whereNumber('run')->name('contributions.answer');
            Route::post('approvals/{run}/approve', [ContributionController::class, 'approve'])->whereNumber('run')->name('contributions.approve');
            Route::post('approvals/{run}/reject', [ContributionController::class, 'reject'])->whereNumber('run')->name('contributions.reject');
            Route::patch('approvals/{run}/correction', [ContributionController::class, 'correction'])->whereNumber('run')->name('contributions.correction');

            Route::post('documents', [DocumentController::class, 'store'])->name('documents.store');
            Route::patch('documents/{document}', [DocumentController::class, 'update'])->name('documents.update');
            Route::get('documents/{document}/removal', [DocumentController::class, 'removal'])->name('documents.removal');
            Route::delete('documents/{document}', [DocumentController::class, 'destroy'])->name('documents.destroy');
            Route::post('documents/{document}/reprocess', [DocumentController::class, 'reprocess'])->name('documents.reprocess');
            Route::post('documents/{document}/versions', [DocumentVersionController::class, 'store'])->name('documents.versions.store');
            Route::post('documents/{document}/versions/{version}/reject', [DocumentReviewController::class, 'reject'])
                ->scopeBindings()
                ->name('documents.versions.reject');

            Route::post('entities', [EntityController::class, 'store'])->name('entities.store');
            Route::patch('entities/{entity}', [EntityController::class, 'update'])->name('entities.update');
            Route::post('entities/{entity}/archive', [EntityController::class, 'archive'])->name('entities.archive');
            Route::post('entities/{entity}/restore', [EntityController::class, 'restore'])->name('entities.restore');
            Route::post('entities/{entity}/merge', [EntityController::class, 'merge'])->name('entities.merge');
            Route::post('entities/{entity}/identifiers', [EntityIdentifierController::class, 'store'])->name('entities.identifiers.store');
            Route::delete('entities/{entity}/identifiers/{identifier}', [EntityIdentifierController::class, 'destroy'])->scopeBindings()->name('entities.identifiers.destroy');
            Route::post('entities/{entity}/relations', [EntityRelationController::class, 'store'])->name('entities.relations.store');
            Route::delete('entities/{entity}/relations/{relation}', [EntityRelationController::class, 'destroy'])->withoutScopedBindings()->name('entities.relations.destroy');

            // Finding what is known already, and taking that back.
            Route::post('entities/{entity}/find', [LinkRunController::class, 'entity'])->name('link-runs.entity');
            Route::post('entity-types/{entityType}/find', [LinkRunController::class, 'type'])->name('link-runs.type');
            Route::delete('link-runs/{run}', [LinkRunController::class, 'destroy'])->name('link-runs.destroy');

            // What something is about.
            Route::post('facts/{fact}/entities', [EntityLinkController::class, 'fact'])->name('entity-links.fact');
            Route::post('documents/{document}/versions/{version}/entities', [EntityLinkController::class, 'document'])->scopeBindings()->name('entity-links.document');
            Route::post('emails/{email}/entities', [EntityLinkController::class, 'email'])->name('entity-links.email');
            Route::post('folders/{topic}/entities', [EntityLinkController::class, 'topic'])->name('entity-links.topic');
            Route::delete('entity-links/{link}', [EntityLinkController::class, 'destroy'])->name('entity-links.destroy');
            Route::post('entity-links/{link}/correct', [EntityLinkController::class, 'correct'])->name('entity-links.correct');

            // What does not belong here, and putting it back.
            Route::post('facts/{fact}/ignore', [IgnoredKnowledgeController::class, 'ignoreFact'])->name('facts.ignore');
            Route::delete('facts/{fact}/ignore', [IgnoredKnowledgeController::class, 'restoreFact'])->name('facts.restore');
            Route::post('documents/{document}/ignore', [IgnoredKnowledgeController::class, 'ignoreDocument'])->name('documents.ignore');
            Route::delete('documents/{document}/ignore', [IgnoredKnowledgeController::class, 'restoreDocument'])->name('documents.restore');

            Route::post('folders', [KnowledgeTopicController::class, 'store'])->name('topics.store');
            Route::post('folders/approve', [KnowledgeTopicController::class, 'approveAll'])->name('topics.approve-all');
            Route::patch('folders/{topic}', [KnowledgeTopicController::class, 'update'])->name('topics.update');
            Route::post('folders/{topic}/approve', [KnowledgeTopicController::class, 'approve'])->name('topics.approve');
            Route::post('folders/{topic}/move', [KnowledgeTopicController::class, 'move'])->name('topics.move');
            Route::post('folders/{topic}/merge', [KnowledgeTopicController::class, 'merge'])->name('topics.merge');
            Route::delete('folders/{topic}', [KnowledgeTopicController::class, 'destroy'])->name('topics.destroy');
            Route::post('folders/{topic}/links', [KnowledgeTopicController::class, 'link'])->name('topics.links.store');
            Route::delete('folders/{topic}/links/{link}', [KnowledgeTopicController::class, 'unlink'])->scopeBindings()->name('topics.links.destroy');
        });
    });
});

// Not tenant-gated: someone healing out of a bad account state still needs to
// be able to switch, and switching must work before email verification.
Route::middleware(['auth'])->group(function () {
    Route::get('account-switcher', AccountSwitcherController::class)
        ->name('account-switcher');
    Route::put('current-account', [CurrentAccountController::class, 'update'])
        ->name('current-account.update');
});

// Gmail pushes here through Cloud Pub/Sub. No session and no CSRF token: the
// request is authenticated by the Google-signed OIDC token instead.
Route::post('webhooks/gmail', GmailWebhookController::class)
    ->withoutMiddleware([PreventRequestForgery::class])
    ->name('webhooks.gmail');

// Links in Howy's mails, opened without logging in. The account comes from the
// link itself, a token only this app makes (ResolveTenantFromMailLink).
Route::prefix('m')->name('mail-links.')->middleware('throttle:60,1')->group(function () {
    Route::middleware('mail-link:unsubscribe')->group(function () {
        Route::get('unsubscribe/{token}', [UnsubscribeController::class, 'show'])->name('unsubscribe.show');
        // A mail client's one-click unsubscribe comes without a session.
        Route::post('unsubscribe/{token}', [UnsubscribeController::class, 'store'])
            ->withoutMiddleware([PreventRequestForgery::class])
            ->name('unsubscribe.store');
    });

    Route::middleware('mail-link:review')->group(function () {
        Route::get('review/{token}', [ReviewContributionController::class, 'show'])->name('review.show');
        Route::post('review/{token}', [ReviewContributionController::class, 'store'])->name('review.store');
    });

    Route::middleware('mail-link:rate')->group(function () {
        Route::get('rate/{token}', [RateAnswerController::class, 'show'])->name('rate.show');
        Route::post('rate/{token}', [RateAnswerController::class, 'store'])->name('rate.store');
    });

    Route::post('renew/{token}', [MailLinkController::class, 'renew'])->middleware('mail-link')->name('renew');
});

require __DIR__.'/settings.php';
require __DIR__.'/admin.php';
