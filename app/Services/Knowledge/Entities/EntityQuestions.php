<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\AccountTopic;
use App\Enums\EntityIdentifierKind;
use App\Enums\EntityOrigin;
use App\Enums\MentionAnswer;
use App\Events\AccountChanged;
use App\Jobs\Knowledge\JudgeClaims;
use App\Models\Entity;
use App\Models\EntityMention;
use App\Models\EntityMentionTarget;
use App\Models\EntityType;
use App\Models\Run;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * What a person says of a name, and what approving makes of it. An answer
 * counts at once for everything that depends on it; only approving creates
 * what is new, makes the links and, when that was asked, remembers the name.
 */
class EntityQuestions
{
    public function __construct(
        private readonly EntityCatalog $catalog,
        private readonly EntityLinks $links,
    ) {}

    /**
     * @param  Collection<int, EntityMention>  $mentions  that are one question
     * @param  MentionAnswer|null  $answer  null: what Howy suggests, again
     * @param  bool  $remember  the name as another name of it
     */
    public function answer(Collection $mentions, ?MentionAnswer $answer, User $by, ?Entity $entity = null, ?EntityType $type = null, ?string $name = null, bool $remember = false): void
    {
        if ($answer === MentionAnswer::Existing && $entity === null) {
            throw new InvalidArgumentException('Which one is it?');
        }

        if ($answer === MentionAnswer::New) {
            if ($type === null || trim((string) $name) === '') {
                throw new InvalidArgumentException('What is it called, and of which kind is it?');
            }

            // There is one by that name: that is the one.
            $there = Entity::query()->where('entity_type_id', $type->id)->where('normalized_name', EntityNames::normalize((string) $name))->first();

            if ($there !== null) {
                [$answer, $entity] = [MentionAnswer::Existing, $there];
            }
        }

        $values = [
            'resolution' => $answer,
            'chosen_entity_id' => $answer === MentionAnswer::Existing ? $entity->id : null,
            'chosen_type_id' => $answer === MentionAnswer::New ? $type?->id : null,
            'chosen_name' => $answer === MentionAnswer::New ? trim((string) $name) : null,
            'remember' => $remember && $answer?->isEntity() === true,
            'resolved_by_user_id' => $answer === null ? null : $by->id,
            'resolved_at' => $answer === null ? null : now(),
        ];

        $changed = collect();

        foreach ($mentions->concat($answer === null ? [] : $this->elsewhereInThread($mentions)) as $mention) {
            $before = $mention->scopeId();
            $mention->update($values);

            // What is new has nothing known of it, what stays out is not
            // compared: the rest was held against something else.
            if ($mention->scopeId() !== $before && $mention->answer !== MentionAnswer::Outside && ($mention->scopeId() ?? 1) > 0) {
                $mention->update(['judging_at' => now()]);
                $changed->push($mention->id);
            }
        }

        if ($changed->isNotEmpty()) {
            JudgeClaims::dispatch(array_values(array_map(intval(...), $changed->all())))->afterCommit();
        }

        $first = $mentions->first();

        if ($first !== null) {
            AccountChanged::dispatch($first->account_id, AccountTopic::Approvals);
        }
    }

    /**
     * Approved: what is new exists from now on, what is about it is linked,
     * and the answer is remembered.
     *
     * @param  Collection<int, EntityMention>  $mentions  that are one question
     */
    public function settle(Collection $mentions, User $by): void
    {
        /** @var EntityMention|null $lead */
        $lead = $mentions->first(fn (EntityMention $mention): bool => $mention->resolution !== null) ?? $mentions->first(fn (EntityMention $mention): bool => $mention->answer !== null);

        if ($lead === null) {
            return;
        }

        $entity = $this->entityOf($lead, $by);
        $origin = $lead->resolution !== null ? EntityOrigin::Manual : EntityOrigin::Ai;

        foreach ($mentions as $mention) {
            $targets = $mention->targets()->with(['statement', 'fact', 'documentVersion'])->get();

            if ($entity !== null) {
                foreach ($targets as $target) {
                    $this->link($entity, $target, $origin, $by);
                }

                $this->linkMail($entity, $mention, $origin, $by);
            }

            EntityMentionTarget::query()->whereKey($targets->modelKeys())->delete();

            $mention->update([
                'resolution' => $lead->answer,
                'chosen_entity_id' => $entity?->id,
                'resolved_by_user_id' => $lead->resolved_by_user_id ?? $by->id,
                'resolved_at' => $lead->resolved_at ?? now(),
                'judging_at' => null,
                'settled_at' => now(),
            ]);
        }
    }

    /**
     * Sure enough to say without asking, of what is published already.
     */
    public function settleCertain(EntityMention $mention): void
    {
        if (! $mention->certain || $mention->answer !== MentionAnswer::Existing || $mention->entity === null) {
            return;
        }

        foreach ($mention->targets()->with(['statement', 'fact', 'documentVersion'])->get() as $target) {
            $this->link($mention->entity, $target, EntityOrigin::Ai, null);
        }
    }

    private function entityOf(EntityMention $lead, User $by): ?Entity
    {
        if ($lead->answer === MentionAnswer::Existing) {
            $entity = $lead->entity;
        } elseif ($lead->answer === MentionAnswer::New) {
            $entity = $this->create($lead, $by);
        } else {
            return null;
        }

        if ($entity !== null && $lead->remember && $this->isName($lead->mention)) {
            $this->catalog->identify($entity, EntityIdentifierKind::Alias, $lead->mention, EntityOrigin::Manual, $by);
        }

        return $entity;
    }

    private function create(EntityMention $lead, User $by): ?Entity
    {
        $type = $lead->chosenType ?? $lead->type;
        $name = $lead->chosen_name ?? $lead->new_name;

        if ($type === null || $name === null) {
            return null;
        }

        // Approved a moment ago with something else that names it.
        $there = Entity::query()->where('entity_type_id', $type->id)->where('normalized_name', EntityNames::normalize($name))->first();

        return $there ?? $this->catalog->create(
            $type,
            $name,
            // Other names it gave itself, unless a person named it.
            aliases: $lead->chosen_name === null ? array_values(array_filter($lead->new_aliases ?? [], $this->isName(...))) : [],
            origin: $lead->resolution !== null ? EntityOrigin::Manual : EntityOrigin::Ai,
            by: $by,
        );
    }

    private function link(Entity $entity, EntityMentionTarget $target, EntityOrigin $origin, ?User $by): void
    {
        $on = $target->statement ?? $target->fact ?? $target->documentVersion;

        if ($on !== null) {
            $this->links->link($entity, $on, $origin, $by);
        }
    }

    /**
     * The mail that said so is about it too, and so is its thread.
     */
    private function linkMail(Entity $entity, EntityMention $mention, EntityOrigin $origin, User $by): void
    {
        $email = $mention->run->email ?? $mention->run?->root?->email;

        if ($email !== null) {
            $this->links->link($entity, $email, $origin, $by);
        }
    }

    /**
     * The same name in other mails of the thread that still wait, as long as
     * nobody said anything else there.
     *
     * @param  Collection<int, EntityMention>  $mentions
     * @return Collection<int, EntityMention>
     */
    private function elsewhereInThread(Collection $mentions): Collection
    {
        $first = $mentions->first();
        $email = $first?->run->email ?? $first?->run?->root?->email;

        if ($first === null || $email?->provider_thread_id === null) {
            return collect();
        }

        $runs = Run::query()
            ->whereNull('superseded_at')
            ->whereHas('email', fn (Builder $query) => $query->where('mailbox_id', $email->mailbox_id)->where('provider_thread_id', $email->provider_thread_id))
            ->select('id');

        return EntityMention::query()
            ->where('normalized_mention', $first->normalized_mention)
            ->whereNull('settled_at')
            ->whereNull('resolution')
            ->whereKeyNot($mentions->pluck('id')->all())
            ->whereHas('run', fn (Builder $query) => $query->whereIn('id', $runs)->orWhereIn('root_id', $runs))
            ->get()
            ->toBase();
    }

    private function isName(string $name): bool
    {
        return mb_strlen($name) >= (int) config('knowledge.entities.min_alias_chars') && ! str_contains($name, '@');
    }
}
