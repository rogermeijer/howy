<?php

namespace App\Services\Runs;

use App\Enums\RunKind;
use App\Enums\RunStatus;
use App\Enums\StepStatus;
use App\Models\AiUsageRecord;
use App\Models\Run;
use App\Models\RunStep;
use App\Services\Mail\MailAttachments;
use Illuminate\Support\Collection;

/**
 * A run as the pages show it: on the mail or document it works on, and on the
 * activity page.
 */
class RunPresenter
{
    public function __construct(private readonly MailAttachments $attachments) {}

    /**
     * What run() needs loaded.
     *
     * @return list<string>
     */
    public static function loads(): array
    {
        return ['steps.resolvedBy', 'triggeredBy', 'email', 'documentVersion.document', 'parent.email'];
    }

    /**
     * @return array<string, mixed>
     */
    public function run(Run $run): array
    {
        $waiting = $run->steps->first(fn (RunStep $step): bool => $step->status === StepStatus::Waiting);
        $version = $run->documentVersion;

        return [
            'id' => $run->id,
            'kind' => $run->kind->value,
            'kindLabel' => $run->kind->label(),
            'trigger' => $run->trigger->value,
            'triggerLabel' => $run->trigger->label(),
            'triggeredBy' => $run->triggeredBy?->name,
            'title' => $run->title,
            'status' => $run->status->value,
            'statusLabel' => $run->status->label(),
            'outcome' => $run->outcome?->value,
            'outcomeLabel' => $run->outcome?->label(),
            'error' => RunError::shown($run->error),
            // What it waits for, when it waits for someone itself.
            'waitsFor' => $waiting?->step->label(),
            'isCurrent' => ! $run->isSuperseded(),
            'createdAt' => $run->created_at?->toIso8601String(),
            'startedAt' => $run->started_at?->toIso8601String(),
            'finishedAt' => $run->finished_at?->toIso8601String(),
            'email' => $run->email === null ? null : [
                'id' => $run->email->id,
                'subject' => $run->email->subject,
                'from' => $run->email->from_name ?? $run->email->from_email,
            ],
            'document' => $version === null ? null : [
                'id' => $version->document_id,
                'title' => $version->document->title,
                'versionId' => $version->id,
                'versionNumber' => $version->version_number,
                'status' => $version->displayStatus()->value,
            ],
            // The mail that brought the document it learns from.
            'from' => $run->document_version_id !== null && $run->parent?->email !== null ? [
                'id' => $run->parent->email->id,
                'subject' => $run->parent->email->subject,
            ] : null,
            'canRerun' => $this->canRerun($run),
            'steps' => array_values($run->steps->map(fn (RunStep $step): array => [
                'step' => $step->step->value,
                'label' => $step->step->label(),
                'status' => $step->status->value,
                'attempts' => $step->attempts,
                'startedAt' => $step->started_at?->toIso8601String(),
                'finishedAt' => $step->finished_at?->toIso8601String(),
                'error' => RunError::shown($step->error),
                'resolution' => $step->resolution?->value,
                'resolvedBy' => $step->resolvedBy?->name,
                'meta' => $this->meta($step),
            ])->all()),
        ];
    }

    /**
     * @return array<string, mixed>|object
     */
    private function meta(RunStep $step): array|object
    {
        $meta = $step->meta ?? [];
        $reason = $meta['reason'] ?? null;

        // A step skipped for want of an AI provider was just skipped.
        if (is_string($reason) && $step->status === StepStatus::Skipped && RunError::isHidden($reason)) {
            unset($meta['reason']);
        }

        return $meta === [] ? (object) [] : $meta;
    }

    /**
     * Run again: what is not being worked on, and is not replaced already.
     * A version that was turned down keeps no file to work on, so the mail it
     * came with must still be there to fetch it from.
     */
    public function canRerun(Run $run): bool
    {
        return ! $run->isSuperseded()
            && ! $run->status->isActive()
            && match (true) {
                $run->kind === RunKind::Learn && ! $run->learnsFromText() => $run->documentVersion !== null && (! $run->documentVersion->isRejected() || $this->attachments->carrier($run->documentVersion) !== null),
                // A document of it may be underway; reading it again leaves that be.
                default => $run->email !== null && ($run->status !== RunStatus::Cancelled || $run->kind === RunKind::Read),
            };
    }

    /**
     * What the AI calls of these runs cost, together.
     *
     * @param  Collection<int, int>  $runIds
     * @return array{calls: int, tokens: int, costMicros: int}
     */
    public function cost(Collection $runIds): array
    {
        $row = AiUsageRecord::query()
            ->whereIn('run_id', $runIds)
            ->toBase()
            ->selectRaw('count(*) as calls, coalesce(sum(input_tokens + output_tokens), 0) as tokens, coalesce(sum(estimated_cost_micros), 0) as cost')
            ->first();

        return [
            'calls' => (int) ($row->calls ?? 0),
            'tokens' => (int) ($row->tokens ?? 0),
            'costMicros' => (int) ($row->cost ?? 0),
        ];
    }
}
