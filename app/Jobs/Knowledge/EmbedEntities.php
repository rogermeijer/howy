<?php

namespace App\Jobs\Knowledge;

use App\Jobs\Concerns\DispatchesOnCommit;
use App\Models\Entity;
use App\Models\EntityIdentifier;
use App\Services\Knowledge\Ai\AiGateway;
use App\Tenancy\Concerns\InteractsWithTenancy;
use App\Tenancy\Contracts\TenantAware;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Embeds what the account keeps track of and has no embedding yet, or not any
 * more: its name, kind, description and other names. Unique per account.
 */
class EmbedEntities implements ShouldBeUniqueUntilProcessing, ShouldQueue, TenantAware
{
    use DispatchesOnCommit, InteractsWithTenancy, Queueable;

    public int $timeout = 600;

    public function __construct()
    {
        $this->rememberTenant();
        $this->onQueue((string) config('knowledge.queue'));
    }

    public function uniqueId(): string
    {
        return (string) $this->tenantAccountId;
    }

    public function handle(AiGateway $ai): void
    {
        if (! $ai->enabled()) {
            return;
        }

        Entity::query()->with(['type', 'identifiers'])->whereNull('embedding')->chunkById(200, function ($entities) use ($ai): void {
            $vectors = $ai->embed(array_values($entities->map(fn (Entity $entity): string => trim(implode(' ', array_filter([
                $entity->name,
                "({$entity->type->name})",
                $entity->description,
                // Names only: domains and addresses never leave the application.
                $entity->identifiers->filter(fn (EntityIdentifier $identifier): bool => $identifier->kind->isName())->pluck('value')->implode(', '),
            ]))))->all()), 'embed');

            foreach ($entities->values() as $index => $entity) {
                $entity->updateQuietly(['embedding' => $vectors[$index]]);
            }
        });
    }
}
