<?php

namespace App\Services\Mail;

/**
 * The attachments of one mail that wait for a decision, downloaded to temp
 * files for the length of one reading, by their index in the mail.
 */
final class PreparedAttachments
{
    /**
     * @param  array<int, string>  $files  index in the mail's attachments => temp file
     * @param  array<int, string>  $returning  turned down before, and for a new judgement now
     */
    public function __construct(private array $files = [], private array $returning = []) {}

    public function hasNew(): bool
    {
        return $this->files !== [] || $this->returning !== [];
    }

    public function has(int $index): bool
    {
        return isset($this->files[$index]);
    }

    public function path(int $index): ?string
    {
        return $this->files[$index] ?? null;
    }

    /**
     * @return array<int, string>
     */
    public function returning(): array
    {
        return $this->returning;
    }

    public function count(): int
    {
        return count($this->files) + count($this->returning);
    }

    public function cleanup(): void
    {
        foreach ([...$this->files, ...$this->returning] as $file) {
            @unlink($file);
        }

        $this->files = [];
        $this->returning = [];
    }
}
