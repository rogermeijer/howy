<?php

namespace App\Concerns;

/**
 * What every request from a check page carries.
 */
trait ContributionValidationRules
{
    /**
     * The fingerprints of the parts that were on the page.
     *
     * @return array<string, array<int, string>>
     */
    protected function seenRules(): array
    {
        return [
            'seen' => ['required', 'array'],
            'seen.*' => ['required', 'string', 'size:64'],
        ];
    }
}
