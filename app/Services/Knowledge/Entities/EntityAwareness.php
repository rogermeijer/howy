<?php

namespace App\Services\Knowledge\Entities;

use App\Facades\Tenancy;
use App\Models\Account;
use App\Models\EntityRelationType;
use App\Models\EntityType;
use App\Services\Knowledge\KnowledgeLanguage;
use Illuminate\Support\Facades\DB;

/**
 * Whether the account keeps track of which client or project knowledge is
 * about. Switched off, nothing is recognised any more; what is there stays and
 * keeps its effect.
 */
class EntityAwareness
{
    /** The kinds it offers to start with; the person who switches it on picks. */
    public const array EXAMPLES = ['client', 'project'];

    public static function enabled(): bool
    {
        return Tenancy::account()->entity_awareness;
    }

    /**
     * Without any kinds yet, it makes the examples that were picked: rows like
     * any other, to rename or remove.
     *
     * @param  list<string>  $examples
     * @param  bool  $related  projects belong to clients, when there are both
     */
    public function enable(Account $account, array $examples = [], bool $related = false): void
    {
        DB::transaction(function () use ($account, $examples, $related): void {
            $account->entity_awareness = true;
            $account->save();

            if (EntityType::query()->doesntExist()) {
                $this->seed($examples, $related);
            }
        });
    }

    public function disable(Account $account): void
    {
        $account->entity_awareness = false;
        $account->save();
    }

    /**
     * In the knowledge base's language: the model reads them.
     *
     * @param  list<string>  $examples
     */
    private function seed(array $examples, bool $related): void
    {
        $locale = KnowledgeLanguage::locale()->value;

        $client = ! in_array('client', $examples, true) ? null : EntityType::create([
            'name' => (string) __('Client', locale: $locale),
            'description' => (string) __('An organisation we work for.', locale: $locale),
            'identification' => (string) __('The name of a company, a mail domain, people who work there.', locale: $locale),
            'sort_order' => 1,
        ]);

        $project = ! in_array('project', $examples, true) ? null : EntityType::create([
            'name' => (string) __('Project', locale: $locale),
            'description' => (string) __('Work with a beginning and an end, mostly for a client.', locale: $locale),
            'identification' => (string) __('The name of a project, often shortened, with a date or a place.', locale: $locale),
            'sort_order' => 2,
        ]);

        if ($client === null || $project === null || ! $related) {
            return;
        }

        EntityRelationType::create([
            'name' => (string) __('project of', locale: $locale),
            'inverse_name' => (string) __('has project', locale: $locale),
            'shares_knowledge' => true,
            'from_entity_type_id' => $project->id,
            'to_entity_type_id' => $client->id,
        ]);
    }
}
