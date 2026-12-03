<?php

namespace App\Services\Knowledge\Search;

use App\Enums\DocumentType;
use App\Enums\FactStatus;
use Carbon\CarbonInterface;

final readonly class SearchQuery
{
    /**
     * @param  list<DocumentType>  $documentTypes  empty: all types
     * @param  list<FactStatus>  $factStatuses
     * @param  int|null  $topicId  only content filed in this folder or below
     * @param  string|null  $language  full-text configuration; null: the account's language
     * @param  list<int>|null  $entityIds  null: whatever it is about; none: the whole organisation only;
     *                                     else what is about one of these, and the whole organisation
     * @param  bool  $companyWide  with entities, also what is about the whole organisation
     */
    public function __construct(
        public string $text,
        public array $documentTypes = [],
        public ?CarbonInterface $effectiveFrom = null,
        public ?CarbonInterface $effectiveUntil = null,
        public array $factStatuses = [FactStatus::Core, FactStatus::Supplementary],
        public bool $includeFacts = true,
        public ?int $topicId = null,
        public ?int $candidateLimit = null,
        public ?int $maxTokens = null,
        public ?string $language = null,
        public ?array $entityIds = null,
        public bool $companyWide = true,
    ) {}
}
