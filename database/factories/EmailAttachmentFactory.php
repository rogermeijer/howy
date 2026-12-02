<?php

namespace Database\Factories;

use App\Enums\AttachmentDecision;
use App\Models\Email;
use App\Models\EmailAttachment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * account_id is deliberately absent: BelongsToAccount fills it from the context.
 *
 * @extends Factory<EmailAttachment>
 */
class EmailAttachmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'email_id' => Email::factory(),
            'position' => 0,
            'decision' => AttachmentDecision::Ignored,
        ];
    }
}
