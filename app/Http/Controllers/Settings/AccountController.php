<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Accounts\ChangeKnowledgeLanguage;
use App\Enums\Locale;
use App\Enums\MailboxStatus;
use App\Facades\Tenancy;
use App\Http\Controllers\Concerns\PresentsGoLive;
use App\Http\Controllers\Concerns\PresentsMailboxes;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\AccountUpdateRequest;
use App\Http\Requests\Settings\KnowledgeLanguageUpdateRequest;
use App\Models\Account;
use App\Models\EntityRelationType;
use App\Models\EntityType;
use App\Models\KnowledgeProfile;
use App\Models\Mailbox;
use App\Services\Gmail\MailboxImporter;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AccountController extends Controller
{
    use PresentsGoLive;
    use PresentsMailboxes;

    /**
     * Show the settings for the account the user is currently working in.
     */
    public function edit(Request $request, MailboxImporter $importer): Response
    {
        $account = Tenancy::account();
        $isAdmin = $request->user()->isAdminOf($account);

        $mailboxes = $this->withMailboxDetails(Mailbox::query())
            ->where('status', '!=', MailboxStatus::Disconnected)
            ->oldest()
            ->get()
            ->map(fn (Mailbox $mailbox): array => $this->presentMailbox($mailbox, $importer, $isAdmin));

        return Inertia::render('settings', [
            'account' => [
                'id' => $account->id,
                'name' => $account->name,
                'domain' => $account->domain,
                'locale' => $account->locale->value,
                'knowledgeLocale' => $account->knowledge_locale->value,
                'timezone' => $account->timezone,
            ],
            'knowledgeProfile' => $this->knowledgeProfile(),
            'entityAwareness' => $this->entityAwareness($account),
            'canManageAccount' => $isAdmin,
            'canManageMailboxes' => $isAdmin,
            'mailboxes' => $mailboxes,
            // ?connect=mailbox opens the connect dialog, so the inbox banner can
            // link straight to it.
            'openConnect' => $isAdmin && $request->query('connect') === 'mailbox',
            'locales' => array_map(
                fn (Locale $locale): array => ['value' => $locale->value, 'label' => $locale->label()],
                Locale::cases(),
            ),
            'timezones' => DateTimeZone::listIdentifiers(),
            // A rule for one of these would let in everyone on it.
            'publicDomains' => config('mailboxes.public_domains'),
            'mailFacts' => $this->mailFacts(),
            ...$this->goLiveProps(),
        ]);
    }

    /**
     * Which kinds of things Howy keeps track of, and how they relate.
     *
     * @return array<string, mixed>
     */
    private function entityAwareness(Account $account): array
    {
        return [
            'enabled' => $account->entity_awareness,
            'types' => EntityType::query()->withCount('entities')->orderBy('sort_order')->orderBy('name')->get()->map(fn (EntityType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'description' => $type->description,
                'identification' => $type->identification,
                'isEnabled' => $type->is_enabled,
                'aiMayPropose' => $type->ai_may_propose,
                'count' => (int) $type->getAttribute('entities_count'),
                'inUse' => $type->isInUse(),
            ])->values()->all(),
            'relationTypes' => EntityRelationType::query()->withCount('relations')->orderBy('name')->get()->map(fn (EntityRelationType $type): array => [
                'id' => $type->id,
                'name' => $type->name,
                'inverseName' => $type->inverse_name,
                'sharesKnowledge' => $type->shares_knowledge,
                'fromTypeId' => $type->from_entity_type_id,
                'toTypeId' => $type->to_entity_type_id,
                'count' => (int) $type->getAttribute('relations_count'),
            ])->values()->all(),
        ];
    }

    /**
     * What the knowledge base is about, and who keeps that up to date.
     *
     * @return array<string, mixed>
     */
    private function knowledgeProfile(): array
    {
        $profile = KnowledgeProfile::query()->with('editedBy')->first();
        $isManual = $profile?->isManual() ?? false;

        return [
            'text' => $profile?->text,
            'isManual' => $isManual,
            // Handed back, and still saying what the administrator wrote.
            'isBeingWritten' => $profile !== null && ! $isManual && $profile->text !== null && $profile->input_hash === null,
            'writtenAt' => $profile?->written_at?->toIso8601String(),
            'writtenBy' => $profile?->editedBy?->name,
            'maxLength' => (int) config('knowledge.fit.profile_max_chars'),
        ];
    }

    /**
     * Update the current account's name, domain, language and timezone.
     */
    public function update(AccountUpdateRequest $request): RedirectResponse
    {
        Tenancy::account()->fill($request->validated())->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Account updated.')]);

        return to_route('settings');
    }

    /**
     * The language the knowledge base is built in.
     */
    public function updateKnowledgeLanguage(KnowledgeLanguageUpdateRequest $request, ChangeKnowledgeLanguage $change): RedirectResponse
    {
        $account = Tenancy::account();
        $changed = $change->handle($account, $request->validated('knowledge_locale'));

        Inertia::flash('toast', ['type' => 'success', 'message' => $changed
            ? __('The knowledge base is now built in :language. Howy is translating what it already holds.', ['language' => $account->knowledge_locale->label()])
            : __('Account updated.')]);

        return to_route('settings');
    }
}
