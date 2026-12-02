<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\MentionAnswer;

/**
 * A mention as it was read, before it is written down.
 */
final readonly class MentionDraft
{
    /**
     * @param  MentionAnswer|null  $suggestion  null: Howy has no idea
     * @param  bool  $certain  nobody has to look at it
     * @param  list<int>  $candidateIds  what else it can be
     * @param  list<string>  $newAliases
     * @param  bool  $role  no name, but a role or a blank in a document that names nobody for it
     */
    public function __construct(
        public string $mention,
        public ?int $typeId,
        public ?MentionAnswer $suggestion,
        public bool $certain = false,
        public ?int $entityId = null,
        public array $candidateIds = [],
        public ?string $newName = null,
        public array $newAliases = [],
        public ?string $reason = null,
        public ?string $context = null,
        public bool $role = false,
    ) {}
}
