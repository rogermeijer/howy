<?php

namespace App\Http\Controllers;

use App\Enums\EntityStatus;
use App\Enums\InboxSource;
use App\Enums\MailboxStatus;
use App\Enums\RunKind;
use App\Enums\RunStatus;
use App\Enums\RunTrigger;
use App\Facades\Tenancy;
use App\Models\Entity;
use App\Models\Mailbox;
use App\Services\Inbox\InboxConversations;
use App\Services\Inbox\InboxFilters;
use App\Services\Inbox\InboxRows;
use App\Services\Knowledge\Entities\EntityAwareness;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * What came in and what Howy did with it, one row per conversation, for
 * everyone in the account. Deciding and running again stay with its admins.
 */
class InboxController extends Controller
{
    public function index(Request $request, InboxConversations $conversations, InboxRows $rows): Response
    {
        $filters = InboxFilters::from($request);
        $page = $conversations->page($filters);
        $data = $rows->of(array_values(array_map(fn (object $row): string => $row->conversation, $page->items())));
        $aware = EntityAwareness::enabled();

        return Inertia::render('inbox', [
            'conversations' => [
                'data' => $data,
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'from' => $page->firstItem(),
                'to' => $page->lastItem(),
                'prev_page_url' => $page->previousPageUrl(),
                'next_page_url' => $page->nextPageUrl(),
            ],
            'filters' => $filters->toArray(),
            'counts' => [
                'waiting' => $conversations->count($filters->withStatus(RunStatus::ActionRequired)),
                'failed' => $conversations->count($filters->withStatus(RunStatus::Failed)),
            ],
            'options' => [
                'statuses' => array_map(fn (RunStatus $item): array => ['value' => $item->value, 'label' => $item->label()], RunStatus::cases()),
                'kinds' => array_map(fn (RunKind $item): array => ['value' => $item->value, 'label' => $item->label()], RunKind::cases()),
                'triggers' => array_map(fn (RunTrigger $item): array => ['value' => $item->value, 'label' => $item->label()], RunTrigger::cases()),
                'sources' => array_map(fn (InboxSource $item): array => ['value' => $item->value, 'label' => $item->label()], InboxSource::cases()),
                // Clients, projects and the like, by kind; only while Howy keeps track of them.
                'about' => $aware ? Entity::query()
                    ->with('type')
                    ->where('status', EntityStatus::Active)
                    ->get()
                    ->sortBy(fn (Entity $entity): array => [$entity->type->sort_order, $entity->type->name, $entity->name])
                    ->map(fn (Entity $entity): array => ['value' => (string) $entity->id, 'label' => $entity->name, 'group' => $entity->type->name])
                    ->values()
                    ->all() : [],
            ],
            'entityAwareness' => $aware,
            'hasMailbox' => Mailbox::query()->where('status', '!=', MailboxStatus::Disconnected)->exists(),
            'canManageMailboxes' => $request->user()->isAdminOf(Tenancy::account()),
        ]);
    }
}
