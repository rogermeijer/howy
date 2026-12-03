<?php

namespace App\Services\Inbox;

use App\Enums\InboxSource;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Run;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * The inbox: one row per conversation, newest first. What Howy did is the base
 * (the runs nothing else set off); a conversation is what they are about:
 *
 * - `t:mailbox:thread` an email thread, whatever its mails set off;
 * - `d:document` an uploaded document, every version of it;
 * - `e:entity` / `k:type` finding what is known about a client, project or kind;
 * - `r:run` anything else, such as a correction.
 *
 * Mail without a run stands in its thread: one waiting to be read always, one
 * Howy left alone only when asked for.
 *
 * Every part is built from scoped Eloquent builders; the grouping selects from
 * them, never from a tenant table directly.
 */
class InboxConversations
{
    /**
     * @return LengthAwarePaginator<int, object{conversation: string, last_at: string}>
     */
    public function page(InboxFilters $filters, int $perPage = 50): LengthAwarePaginator
    {
        return $this->grouped($filters)
            ->orderByDesc('last_at')
            ->orderBy('conversation')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * How many conversations there are with these filters.
     */
    public function count(InboxFilters $filters): int
    {
        return DB::query()->fromSub($this->grouped($filters), 'conversations')->count();
    }

    private function grouped(InboxFilters $filters): QueryBuilder
    {
        $parts = $this->runs($filters)->toBase();

        if ($this->showsUnread($filters)) {
            $parts->unionAll($this->unread($filters)->toBase());
        }

        return DB::query()
            ->fromSub($parts, 'parts')
            ->selectRaw('coalesce(thread, document, own) as conversation')
            ->selectRaw('max(at) as last_at')
            ->groupByRaw('coalesce(thread, document, own)');
    }

    /**
     * The runs nothing else set off, each with the conversation it belongs to.
     *
     * @return Builder<Run>
     */
    private function runs(InboxFilters $filters): Builder
    {
        return Run::query()
            ->current()
            ->whereNull('parent_id')
            ->selectRaw('runs.created_at as at')
            ->addSelect([
                'thread' => Email::query()
                    ->selectRaw("'t:' || emails.mailbox_id || ':' || emails.provider_thread_id")
                    ->whereColumn('emails.id', 'runs.email_id'),
                'document' => DocumentVersion::query()
                    ->selectRaw("'d:' || document_versions.document_id")
                    ->whereColumn('document_versions.id', 'runs.document_version_id'),
            ])
            ->selectRaw("case when runs.entity_id is not null then 'e:' || runs.entity_id when runs.entity_type_id is not null then 'k:' || runs.entity_type_id else 'r:' || runs.id end as own")
            ->when($filters->status !== null, fn (Builder $query) => $query->where('status', $filters->status))
            ->when($filters->trigger !== null, fn (Builder $query) => $query->where('trigger', $filters->trigger))
            ->when($filters->kind !== null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('kind', $filters->kind)
                ->orWhereHas('currentChildren', fn (Builder $query) => $query->where('kind', $filters->kind))))
            ->when($filters->source, fn (Builder $query, InboxSource $source) => match ($source) {
                InboxSource::Mail => $query->whereNotNull('email_id'),
                InboxSource::Upload => $query->whereNull('email_id')->whereNotNull('document_version_id'),
                InboxSource::Manual => $query->whereNull('email_id')->whereNull('document_version_id'),
            })
            ->when($filters->about === InboxFilters::ORGANISATION, fn (Builder $query) => $query
                ->whereNull('entity_id')
                ->whereNull('entity_type_id')
                ->whereDoesntHave('email.entityLinks')
                ->whereDoesntHave('documentVersion.entityLinks'))
            ->when(is_int($filters->about), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('entity_id', $filters->about)
                ->orWhereHas('email.entityLinks', fn (Builder $links) => $links->where('entity_id', $filters->about))
                ->orWhereHas('documentVersion.entityLinks', fn (Builder $links) => $links->where('entity_id', $filters->about))))
            // What was read and led to nothing is left out unless asked for.
            ->when(! $filters->all && $filters->status === null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('outcome', '!=', RunOutcome::NoAction)
                ->orWhereNull('outcome')
                ->orWhere('status', '!=', RunStatus::Done)));
    }

    /**
     * Only the filters that mail without a run can meet.
     */
    private function showsUnread(InboxFilters $filters): bool
    {
        return $filters->status === null
            && $filters->kind === null
            && $filters->trigger === null
            && ($filters->source === null || $filters->source === InboxSource::Mail)
            && ! is_int($filters->about);
    }

    /**
     * Mail Howy has not read: one still to be read, or, when asked for, one it
     * left alone.
     *
     * @return Builder<Email>
     */
    private function unread(InboxFilters $filters): Builder
    {
        return Email::query()
            ->whereDoesntHave('runs')
            ->when(! $filters->all, fn (Builder $query) => $query->whereNull('skip_reason'))
            ->when($filters->about === InboxFilters::ORGANISATION, fn (Builder $query) => $query->whereDoesntHave('entityLinks'))
            ->selectRaw('emails.received_at as at')
            ->selectRaw("'t:' || emails.mailbox_id || ':' || emails.provider_thread_id as thread")
            ->selectRaw('null::text as document')
            ->selectRaw("'m:' || emails.id as own");
    }
}
