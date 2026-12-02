<?php

namespace App\Services\Knowledge\Review\Contribution;

use App\Enums\RunKind;
use App\Enums\RunOutcome;
use App\Enums\RunStatus;
use App\Enums\RunTrigger;
use App\Enums\SourceKind;
use App\Models\DocumentSource;
use App\Models\Email;
use App\Models\Run;
use App\Services\Knowledge\Entities\EntityScope;
use Illuminate\Support\Collection;

/**
 * Finds what belongs to one mail or upload. That is more than what hangs
 * under one run: a mail read again keeps its earlier statements waiting until
 * the new reading learned something, and a file added by hand to a mail Howy
 * did not read has a run of its own.
 */
class Contributions
{
    /**
     * The run a contribution is known by now, for any run of it: replaced
     * runs too, so an old link keeps working.
     */
    public function rootOf(Run $run): Run
    {
        if ($run->isSuperseded() && $run->documentVersion !== null) {
            $run = $run->documentVersion->currentRun ?? $run;
        }

        $root = $run->root ?? $run;

        return $root->email->readRun ?? $root;
    }

    /**
     * Where a document of it is looked at again: the mail that brought it
     * once more has it now.
     */
    public function movedTo(Run $root): ?Run
    {
        return Run::query()
            ->with('documentVersion.currentRun')
            ->where('root_id', $root->id)
            ->whereNotNull('document_version_id')
            ->whereNotNull('superseded_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (Run $run): ?Run => $run->documentVersion?->currentRun)
            ->first(fn (?Run $run): bool => $run !== null && $run->rootKey() !== $root->id);
    }

    public function of(Run $root): Contribution
    {
        $email = $root->email ?? $this->mailOf($root);

        return new Contribution($root, $email, $this->texts($root), $this->documents($root));
    }

    /**
     * Everything that waits, one per mail or upload, the latest first.
     *
     * @param  Collection<int, Run>  $runs
     * @return Collection<int, Contribution>
     */
    public function among(Collection $runs): Collection
    {
        return $runs
            ->map(fn (Run $run): Run => $this->rootOf($run))
            ->unique('id')
            ->map(fn (Run $root): Contribution => $this->of($root))
            ->values();
    }

    /**
     * @return Collection<int, Run>
     */
    private function texts(Run $root): Collection
    {
        if ($root->email_id === null) {
            return collect();
        }

        return Run::query()
            ->current()
            ->with(['steps.resolvedBy', 'email', 'statements.reviewer', 'statements.corrects', 'statements.fact', ...array_map(fn (string $load): string => 'statements.'.$load, EntityScope::LOADS), ...array_map(fn (string $load): string => 'statements.existingFact.'.$load, EntityScope::LOADS)])
            ->where('kind', RunKind::Learn)
            ->where('email_id', $root->email_id)
            ->where('status', '!=', RunStatus::Cancelled)
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /**
     * @return Collection<int, Run>
     */
    private function documents(Run $root): Collection
    {
        return Run::query()
            ->current()
            ->with(['steps.resolvedBy', 'documentVersion.document.currentVersion', 'documentVersion.approvedBy'])
            ->where('kind', RunKind::Learn)
            ->whereNotNull('document_version_id')
            ->where(fn ($query) => $query->whereKey($root->id)->orWhere('root_id', $root->id))
            ->where('status', '!=', RunStatus::Cancelled)
            // A copy of what is known processed nothing: the other run has it.
            ->where(fn ($query) => $query->whereNull('outcome')->orWhere('outcome', '!=', RunOutcome::Duplicate))
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /**
     * The mail a file came with, when its run does not hang under one.
     */
    private function mailOf(Run $root): ?Email
    {
        if ($root->trigger !== RunTrigger::Attachment || $root->document_version_id === null) {
            return null;
        }

        return DocumentSource::query()
            ->with('email')
            ->where('document_version_id', $root->document_version_id)
            ->where('kind', SourceKind::Mail)
            ->orderBy('id')
            ->first()
            ?->email;
    }
}
