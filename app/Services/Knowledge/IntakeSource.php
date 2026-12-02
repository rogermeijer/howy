<?php

namespace App\Services\Knowledge;

use App\Enums\RunTrigger;
use App\Enums\SourceKind;
use App\Models\Email;
use App\Models\Run;
use App\Models\User;

/**
 * Who or what brings a file in: someone uploading it, or a mail sharing it,
 * with what that mail said about it and the run that read it.
 */
final readonly class IntakeSource
{
    private function __construct(
        public SourceKind $kind,
        public ?User $user = null,
        public ?Email $email = null,
        public ?string $context = null,
        public RunTrigger $trigger = RunTrigger::Upload,
        public ?Run $run = null,
        public ?User $by = null,
    ) {}

    public static function upload(User $user): self
    {
        return new self(SourceKind::Upload, user: $user);
    }

    /**
     * @param  User|null  $by  who asked for it, when a person did
     */
    public static function mail(Email $email, ?string $context = null, RunTrigger $trigger = RunTrigger::Attachment, ?Run $run = null, ?User $by = null): self
    {
        return new self(SourceKind::Mail, email: $email, context: $context, trigger: $trigger, run: $run, by: $by);
    }
}
