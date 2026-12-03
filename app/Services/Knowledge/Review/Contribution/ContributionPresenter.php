<?php

namespace App\Services\Knowledge\Review\Contribution;

use App\Enums\AttachmentDecision;
use App\Enums\DocumentFormat;
use App\Enums\EntityIdentifierKind;
use App\Enums\FactStatus;
use App\Enums\MentionAnswer;
use App\Enums\ProcessingStatus;
use App\Enums\RunKind;
use App\Enums\RunStepType;
use App\Enums\StatementVerdict;
use App\Models\DocumentSection;
use App\Models\DocumentVersion;
use App\Models\EmailAttachment;
use App\Models\Entity;
use App\Models\EntityIdentifier;
use App\Models\EntityMention;
use App\Models\EntityMentionTarget;
use App\Models\EntityType;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\RunStep;
use App\Models\Statement;
use App\Services\Knowledge\Entities\EntityScope;
use App\Services\Knowledge\Review\VersionReviewPresenter;
use App\Services\Mail\Interpretation\InterpretationPresenter;
use App\Services\Mail\MailAttachments;
use App\Services\Runs\RunError;
use App\Support\FileName;
use Illuminate\Support\Collection;

/**
 * A contribution as its check page shows it: what came in, what contradicts
 * what is known, what would be added, and what approving comes to.
 */
class ContributionPresenter
{
    public function __construct(
        private readonly VersionReviewPresenter $versions,
        private readonly InterpretationPresenter $mail,
        private readonly MailAttachments $attachments,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function page(Contribution $contribution, ContributionClaims $claims): array
    {
        $email = $contribution->email;
        $reading = $contribution->root->reading;
        $first = $contribution->documents->first();
        $parts = $this->parts($contribution, $claims);

        return [
            'runId' => $contribution->root->id,
            'waits' => $contribution->waits(),
            'title' => $email === null ? ($first?->documentVersion->document->title ?? $contribution->root->title) : $email->subject,
            'mail' => $email === null ? null : [
                'emailId' => $email->id,
                'from' => $email->from_name ?? $email->from_email,
                'receivedAt' => $email->received_at?->toIso8601String(),
                'summary' => $reading?->summary,
                'text' => trim((string) ($email->content_text ?? $email->body_text ?? $email->snippet)) ?: null,
            ],
            'find' => $contribution->root->kind === RunKind::Link,
            'upload' => $email !== null || $contribution->root->kind === RunKind::Link ? null : [
                'by' => $first?->documentVersion?->uploadedBy?->name,
                'at' => $contribution->root->created_at?->toIso8601String(),
            ],
            'brought' => $this->brought($contribution),
            ...$parts,
            'entityTypes' => EntityType::query()->where('is_enabled', true)->orderBy('sort_order')->orderBy('name')->get()->map(fn (EntityType $type): array => ['id' => $type->id, 'name' => $type->name])->values()->all(),
            'judging' => $claims->questions->judging(),
            'requests' => $this->requests($contribution),
            'counts' => $this->counts($claims, $parts),
            // What is on the page, so what is approved is what was seen.
            'seen' => $this->seen($parts),
            'decided' => $this->decided($contribution),
        ];
    }

    /**
     * What is decided on, part by part.
     *
     * @return array{questions: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, text: array<string, mixed>|null, documents: list<array<string, mixed>>}
     */
    public function parts(Contribution $contribution, ContributionClaims $claims): array
    {
        $text = $claims->in('text');

        return [
            'questions' => $this->questions($contribution, $claims),
            'conflicts' => array_values($claims->conflicts()->map(fn (Collection $group): array => $this->conflict($group, $contribution))->all()),
            'text' => $text->isEmpty() && $contribution->waitingTexts()->isEmpty() ? null : [
                'facts' => $this->rows($text, $contribution),
                'known' => $this->knownStatements($contribution),
            ],
            'documents' => array_values($contribution->waitingDocuments()
                ->map(fn (Run $run): ?array => $run->documentVersion === null ? null : $this->document($run->documentVersion, $claims, $contribution))
                ->filter()
                ->all()),
        ];
    }

    /**
     * A fingerprint per part.
     *
     * @param  array{questions: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, text: array<string, mixed>|null, documents: list<array<string, mixed>>}  $parts
     * @return array<string, string>
     */
    public function seen(array $parts): array
    {
        $seen = ['conflicts' => $this->fingerprint($parts['conflicts']), 'questions' => $this->fingerprint($parts['questions'])];

        if ($parts['text'] !== null) {
            $seen['text'] = $this->fingerprint($parts['text']);
        }

        foreach ($parts['documents'] as $document) {
            $seen['d'.$document['versionId']] = $this->fingerprint($document);
        }

        return $seen;
    }

    /**
     * What a list says of it.
     *
     * @return array<string, mixed>
     */
    public function row(Contribution $contribution, ContributionClaims $claims): array
    {
        $email = $contribution->email;
        $first = $contribution->documents->first();

        return [
            'runId' => $contribution->root->id,
            'title' => $email === null ? ($first?->documentVersion->document->title ?? $contribution->root->title) : $email->subject,
            'from' => $email === null ? null : ($email->from_name ?? $email->from_email),
            'uploadedBy' => $email === null ? $first?->documentVersion?->uploadedBy?->name : null,
            'at' => ($email->received_at ?? $contribution->root->created_at)?->toIso8601String(),
            'documents' => array_values($contribution->waitingDocuments()->map(fn (Run $run): array => [
                'title' => $run->documentVersion?->document->title,
                'replaces' => $run->documentVersion?->document->currentVersion?->version_number,
                'misfit' => $run->documentVersion?->misfit()['label'] ?? null,
            ])->all()),
            'statements' => $claims->in('text')->count(),
            'facts' => $claims->claims->count(),
            'conflicts' => $claims->conflicts()->count(),
            'open' => $this->openConflicts($claims) + $claims->questions->open($claims->claims)->count(),
            'processing' => $contribution->texts->concat($contribution->documents)->filter(fn (Run $run): bool => $run->status->isActive() && $run->worked_at === null)->count(),
            'requests' => count($this->requests($contribution)),
            'find' => $contribution->root->kind === RunKind::Link,
            'correction' => false,
            'questions' => $claims->questions->questions->count(),
        ];
    }

    public function openConflicts(ContributionClaims $claims): int
    {
        return $claims->conflicts()->filter(fn (Collection $group): bool => $group->contains(fn (Claim $claim): bool => $claim->goesIn() === null))->count();
    }

    /**
     * Names in it, and what Howy makes of them.
     *
     * @return list<array<string, mixed>>
     */
    private function questions(Contribution $contribution, ContributionClaims $claims): array
    {
        $open = $claims->questions->open($claims->claims);

        return array_values($claims->questions->questions->map(function (Collection $group, string|int $name) use ($contribution, $open): array {
            /** @var EntityMention $lead */
            $lead = $group->first(fn (EntityMention $mention): bool => $mention->resolution !== null) ?? $group->first(fn (EntityMention $mention): bool => $mention->suggestion !== null) ?? $group->first();
            $targets = $group->flatMap(fn (EntityMention $mention): Collection => $mention->targets->toBase());
            $candidates = Entity::query()->with('type')->whereKey($group->flatMap(fn (EntityMention $mention): array => $mention->candidate_ids ?? [])->unique()->values())->get();
            $documents = $targets->pluck('document_version_id')->filter();

            return [
                'id' => $lead->id,
                'mention' => $lead->mention,
                'context' => $lead->context,
                'reason' => $lead->reason,
                'typeId' => $lead->entity_type_id,
                // Another organisation, or a document's: what is it to us?
                'organisation' => $lead->suggestion === MentionAnswer::Outside || ($lead->suggestion === null && $lead->entity_type_id === null) || ($documents->isNotEmpty() && $lead->suggestion === MentionAnswer::New),
                'suggestion' => $lead->suggestion?->value,
                'certain' => $lead->certain,
                'suggested' => $lead->suggestedEntity === null ? null : $this->entity($lead->suggestedEntity),
                'newName' => $lead->new_name,
                'candidates' => array_values($candidates->map($this->entity(...))->all()),
                'choice' => $lead->resolution?->value,
                'answer' => $lead->answer?->value,
                'entity' => $lead->entity === null ? null : $this->entity($lead->entity),
                'chosenName' => $lead->chosen_name,
                'chosenTypeId' => $lead->chosen_type_id,
                'remember' => $lead->remember,
                'isName' => $this->isNameOf($lead, (string) $name),
                'open' => $open->has($name),
                'judging' => $group->contains(fn (EntityMention $mention): bool => $mention->judging_at !== null),
                'statements' => $targets->pluck('statement_id')->filter()->unique()->count(),
                'facts' => $targets->pluck('knowledge_fact_id')->filter()->unique()->count() - $this->proposedByText($targets, $contribution),
                'documents' => array_values($contribution->waitingDocuments()->filter(fn (Run $run): bool => $documents->contains($run->document_version_id))->map(fn (Run $run): string => (string) $run->documentVersion?->document->title)->all()),
                // Found in what is known already: what it stands in.
                'samples' => $contribution->waitsForNames() ? $this->samples($targets) : [],
            ];
        })->all());
    }

    /**
     * @param  Collection<int, EntityMentionTarget>  $targets
     * @return list<string>
     */
    private function samples(Collection $targets): array
    {
        $facts = KnowledgeFact::query()->whereKey($targets->pluck('knowledge_fact_id')->filter())->orderBy('id')->limit(8)->get();
        $versions = DocumentVersion::query()->with('document')->whereKey($targets->pluck('document_version_id')->filter())->limit(4)->get();

        return [
            ...$facts->map(fn (KnowledgeFact $fact): string => $fact->statement)->all(),
            ...$versions->map(fn (DocumentVersion $version): string => $version->document->title)->all(),
        ];
    }

    /**
     * Facts of the mail's own statements are counted as those.
     *
     * @param  Collection<int, EntityMentionTarget>  $targets
     */
    private function proposedByText(Collection $targets, Contribution $contribution): int
    {
        $own = $contribution->waitingTexts()->flatMap(fn (Run $run): Collection => $run->statements->pluck('fact_id')->toBase())->filter();

        return $targets->pluck('knowledge_fact_id')->filter()->unique()->intersect($own)->count();
    }

    /**
     * @return array{id: int, name: string, type: string}
     */
    private function entity(Entity $entity): array
    {
        return ['id' => $entity->id, 'name' => $entity->name, 'type' => $entity->type->name];
    }

    /**
     * It is written as it is called: there is nothing to remember.
     */
    private function isNameOf(EntityMention $mention, string $normalized): bool
    {
        return $mention->entity !== null && EntityIdentifier::query()
            ->where('entity_id', $mention->entity_id)
            ->whereIn('kind', [EntityIdentifierKind::Name, EntityIdentifierKind::Alias])
            ->where('normalized_value', $normalized)
            ->exists();
    }

    /**
     * @param  Collection<int, Claim>  $group
     * @return array<string, mixed>
     */
    private function conflict(Collection $group, Contribution $contribution): array
    {
        /** @var Claim $first */
        $first = $group->first();
        /** @var KnowledgeFact $known */
        $known = $first->known;

        return [
            'knownId' => $known->id,
            'claims' => array_values($group->map(fn (Claim $claim): array => [
                'key' => $claim->key(),
                'statement' => $claim->source->statement,
                'from' => $this->label($claim, $contribution),
                'about' => $this->about($claim->source),
                ...$this->place($claim),
            ])->all()),
            'known' => $this->versions->known($known),
            // It is from this contribution too.
            'rival' => $first->rival === null ? null : $this->label($first->rival, $contribution),
            'explanation' => $this->versions->readable($group->map(fn (Claim $claim): ?string => $claim->explanation)->filter()->first()),
            'suggestion' => $first->suggestion(),
            'choice' => $first->choice(),
            'decision' => $first->decision(),
        ];
    }

    /**
     * @param  Collection<string, Claim>  $claims
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $claims, Contribution $contribution): array
    {
        return array_values($claims
            ->filter(fn (Claim $claim): bool => ! $claim->hidden && (! $claim->isConflict() || $claim->forced))
            ->map(fn (Claim $claim): array => [
                'key' => $claim->key(),
                'statement' => $claim->source->statement,
                'leftOut' => $claim->goesIn() === false,
                'forced' => $claim->forced,
                'suggestion' => $claim->suggestion(),
                'reason' => $claim->reason,
                'also' => array_values(array_unique(array_map(fn (Claim $repeat): string => $this->label($repeat, $contribution), $claim->also))),
                'fromHistory' => $claim->source instanceof Statement && $claim->source->from_history,
                'corrects' => $claim->source instanceof Statement ? $claim->source->corrects?->statement : null,
                'unchecked' => $claim->source instanceof KnowledgeFact && $claim->source->review_verdict === null,
                'about' => $this->about($claim->source),
                // The rule it differs from; both hold.
                'exception' => $claim->rule === null ? null : [
                    'rule' => $this->versions->known($claim->rule),
                    'explanation' => $this->versions->readable($claim->explanation),
                ],
                ...$this->place($claim),
            ])
            ->all());
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private function about(KnowledgeFact|Statement $claim): array
    {
        $names = EntityScope::names($claim);

        return array_map(fn (int $id, string $name): array => ['id' => $id, 'name' => $name], array_keys($names), $names);
    }

    /**
     * Where a fact of a document can be looked up.
     *
     * @return array{factId: int|null, documentId: int|null}
     */
    private function place(Claim $claim): array
    {
        return $claim->source instanceof KnowledgeFact
            ? ['factId' => $claim->source->id, 'documentId' => $claim->source->document_id]
            : ['factId' => null, 'documentId' => null];
    }

    /**
     * @return array<string, mixed>
     */
    private function document(DocumentVersion $version, ContributionClaims $claims, Contribution $contribution): array
    {
        $decision = $claims->documents[$version->id];
        $in = $claims->in($version->id);

        return [
            ...$this->versions->present($version),
            // Whose it is, is asked as a name: that says whether it belongs.
            ...($claims->questions->ofDocument($version)->isNotEmpty() ? ['misfit' => null] : []),
            'about' => array_values($claims->questions->ofDocument($version)
                ->filter(fn (EntityMention $mention): bool => $mention->scopeId() !== null)
                ->map(fn (EntityMention $mention): array => ['id' => (int) $mention->scopeId(), 'name' => $mention->name()])
                ->all()),
            'leftOut' => $decision['decision'] === Claim::OMIT,
            'forced' => $decision['forced'],
            'suggestion' => $decision['suggestion'],
            'reason' => $decision['reason'],
            // Kept out before; now it is asked once more.
            'turnedDown' => $version->turnedDown(),
            'groups' => $decision['decision'] === Claim::OMIT ? [] : $this->groups($version, $claims, $in, $contribution),
            'known' => array_values(KnowledgeFact::query()
                ->with(['relatedFact.document', 'relatedFact.version'])
                ->where('document_version_id', $version->id)
                ->where('status', FactStatus::Proposed)
                ->where('review_verdict', 'duplicate')
                ->whereNotNull('related_fact_id')
                ->orderBy('id')
                ->get()
                ->filter(fn (KnowledgeFact $fact): bool => ! $in->has('f'.$fact->id))
                ->map(fn (KnowledgeFact $fact): array => [
                    'id' => $fact->id,
                    'statement' => $fact->statement,
                    'existing' => $fact->relatedFact === null ? null : $this->versions->known($fact->relatedFact),
                ])
                ->all()),
            'factsCount' => KnowledgeFact::query()->where('document_version_id', $version->id)->where('status', FactStatus::Proposed)->count(),
        ];
    }

    /**
     * Its sections that say something, or do not belong; all of them when it
     * has no facts, so there is something to leave out.
     *
     * @param  Collection<string, Claim>  $in
     * @return list<array<string, mixed>>
     */
    private function groups(DocumentVersion $version, ContributionClaims $claims, Collection $in, Contribution $contribution): array
    {
        $bySection = $in->groupBy(fn (Claim $claim): int => $claim->source instanceof KnowledgeFact ? (int) $claim->source->section_id : 0);
        $sections = DocumentSection::query()->withCount('chunks')->where('document_version_id', $version->id)->orderBy('ordinal')->get();
        $groups = [];

        foreach ($sections as $section) {
            $state = $claims->sections[$version->id][$section->content_hash];
            $own = $bySection->get($section->id, collect());

            if ($own->isEmpty() && $state['decision'] === Claim::ADD && $state['suggestion'] === Claim::ADD && ($in->isNotEmpty() || $section->chunks_count === 0)) {
                continue;
            }

            $groups[] = [
                'key' => 'h'.$version->id.':'.$section->content_hash,
                'sectionId' => $section->id,
                'heading' => $section->heading_path,
                'change' => $section->change_type->value,
                'leftOut' => $state['decision'] === Claim::OMIT,
                'suggestion' => $state['suggestion'],
                'reason' => $state['reason'],
                'facts' => $this->rows($own, $contribution),
            ];
        }

        return $groups;
    }

    /**
     * What the mail says that was known already.
     *
     * @return list<array{statement: string, existing: array<string, mixed>|null}>
     */
    private function knownStatements(Contribution $contribution): array
    {
        return array_values($contribution->waitingTexts()
            ->flatMap(fn (Run $run): Collection => $run->statements->toBase())
            ->filter(fn (Statement $statement): bool => $statement->verdict === StatementVerdict::Duplicate
                && $statement->review === null
                && in_array($statement->existingFact?->status, FactStatus::live(), true))
            ->map(fn (Statement $statement): array => [
                'statement' => $statement->statement,
                'existing' => $statement->existingFact === null ? null : $this->versions->known($statement->existingFact),
            ])
            ->all());
    }

    /**
     * Everything that came along, and where each thing stands.
     *
     * @return list<array<string, mixed>>
     */
    private function brought(Contribution $contribution): array
    {
        $items = [];

        foreach ($contribution->texts as $run) {
            $items[] = [
                'kind' => 'text',
                'title' => null,
                'state' => match (true) {
                    $run->status->isActive() && $run->worked_at === null => 'processing',
                    $run->waitingStep(RunStepType::ConfirmStatements) !== null => 'waiting',
                    $run->error !== null && $run->outcome === null => 'failed',
                    default => 'done',
                },
                'facts' => $run->statements->count(),
                'reason' => RunError::shown($run->error),
                'runId' => $run->id,
            ];
        }

        foreach ($contribution->documents as $run) {
            $version = $run->documentVersion;

            if ($version === null) {
                continue;
            }

            $items[] = [
                'kind' => 'document',
                'title' => $version->original_filename,
                'state' => match (true) {
                    $version->isApproved() => 'approved',
                    $version->isRejected() => 'rejected',
                    default => match ($version->displayStatus()) {
                        ProcessingStatus::Review => 'waiting',
                        ProcessingStatus::Failed => 'failed',
                        default => 'processing',
                    },
                },
                'facts' => KnowledgeFact::query()->where('document_version_id', $version->id)->count(),
                'reason' => RunError::shown($run->error),
                'runId' => $run->id,
                'documentId' => $version->document_id,
                'versionId' => $version->id,
                'keptOut' => $version->keptOut(),
                ...$this->again($version),
            ];
        }

        return [...$items, ...$this->attachments($contribution)];
    }

    /**
     * Where a file that was kept out can be fetched from again, to be looked
     * at once more.
     *
     * @return array{canAdd: bool, emailId?: int, position?: int}
     */
    private function again(DocumentVersion $version): array
    {
        $carrier = $version->isRejected() ? $this->attachments->carrier($version) : null;

        return $carrier === null ? ['canAdd' => false] : ['canAdd' => true, 'emailId' => $carrier->email_id, 'position' => $carrier->position];
    }

    /**
     * Attachments that did not become a document of this contribution.
     *
     * @return list<array<string, mixed>>
     */
    private function attachments(Contribution $contribution): array
    {
        $email = $contribution->email;

        if ($email === null || $contribution->root->email_id === null) {
            return [];
        }

        $here = $contribution->documents->pluck('document_version_id');
        $decisions = EmailAttachment::query()->with('documentVersion.currentRun.root.email')->where('email_id', $email->id)->get()->keyBy('position');
        $items = [];

        foreach ($email->attachments ?? [] as $position => $attachment) {
            $decision = $decisions->get($position);
            $version = $decision?->documentVersion;

            if ($version !== null && $here->contains($version->id)) {
                continue;
            }

            // Not decided on yet: that happens with the mail it is processed for.
            $waiting = $version === null || $version->isApproved() || $version->isRejected() ? null : $version->currentRun;

            $items[] = [
                'kind' => 'attachment',
                'title' => FileName::clean($attachment['filename']),
                'state' => match (true) {
                    $waiting !== null => 'elsewhere',
                    $version !== null && $version->isRejected() => 'rejected',
                    $version !== null => 'known',
                    $decision?->decision === AttachmentDecision::Failed => 'failed',
                    default => 'left_out',
                },
                'label' => $decision?->standing()?->label(),
                'reason' => $decision?->reason,
                'keptOut' => $version?->keptOut(),
                'position' => $position,
                'emailId' => $email->id,
                // Looked at by a person, it may belong after all.
                'canAdd' => $version === null
                    ? DocumentFormat::detect($attachment['filename'], $attachment['mime_type']) !== null
                    : $version->isRejected() && $email->canFetch($attachment),
                'documentId' => $version?->document_id,
                'elsewhere' => $waiting === null ? null : ['runId' => $waiting->id, 'title' => $waiting->root->email->subject ?? $version->document->title],
            ];
        }

        return $items;
    }

    /**
     * What the sender asked to change about what was taken from their mail,
     * whichever reading of it that was.
     *
     * @return list<array<string, mixed>>
     */
    private function requests(Contribution $contribution): array
    {
        $email = $contribution->email;

        if ($email === null) {
            return [];
        }

        return array_values(Statement::query()
            ->whereHas('run', fn ($query) => $query->where('email_id', $email->id))
            ->whereNotNull('sender_requested_at')
            ->whereNull('sender_handled_at')
            ->orderByDesc('id')
            ->get()
            ->unique('content_hash')
            ->map(fn (Statement $statement): array => [
                'id' => $statement->id,
                'emailId' => $email->id,
                'statement' => $statement->statement,
                'review' => $statement->review?->value,
                'choice' => $statement->sender_choice,
                'correction' => $statement->sender_correction,
                'at' => $statement->sender_requested_at?->toIso8601String(),
            ])
            ->all());
    }

    /**
     * @param  array{questions: list<array<string, mixed>>, conflicts: list<array<string, mixed>>, text: array<string, mixed>|null, documents: list<array<string, mixed>>}  $parts
     * @return array{in: int, replaced: int, out: int, open: int, openQuestions: int, expire: int, documentsOut: int}
     */
    private function counts(ContributionClaims $claims, array $parts): array
    {
        $in = array_filter($parts['documents'], fn (array $document): bool => ! $document['leftOut']);
        $forced = count(array_filter($parts['documents'], fn (array $document): bool => $document['forced']));

        return [
            'in' => $claims->claims->filter(fn (Claim $claim): bool => $claim->goesIn() === true)->count(),
            'replaced' => $claims->conflicts()->filter(fn (Collection $group): bool => $group->contains(fn (Claim $claim): bool => $claim->replaces()))->count(),
            'out' => $claims->claims->filter(fn (Claim $claim): bool => $claim->goesIn() === false)->count(),
            'open' => $this->openConflicts($claims) + $claims->questions->open($claims->claims)->count(),
            'openQuestions' => $claims->questions->open($claims->claims)->count(),
            'expire' => array_sum(array_map(fn (array $document): int => count($document['expiring']), $in)),
            // An older version that gives way to a newer one is not a choice.
            'documentsOut' => count($parts['documents']) - count($in) - $forced,
        ];
    }

    /**
     * What was decided, and by whom.
     *
     * @return list<array<string, mixed>>
     */
    private function decided(Contribution $contribution): array
    {
        $items = [];

        $own = $contribution->root->kind === RunKind::Link ? collect([$contribution->root->loadMissing('steps.resolvedBy')]) : collect();

        foreach ($contribution->texts->concat($contribution->documents)->concat($own) as $run) {
            $step = $run->steps->first(fn (RunStep $step): bool => in_array($step->step, [RunStepType::ConfirmStatements, RunStepType::ConfirmPublish, RunStepType::ConfirmEntities], true) && $step->resolved_at !== null);

            if ($step === null) {
                continue;
            }

            $items[] = [
                'title' => $run->documentVersion?->original_filename,
                'resolution' => $step->resolution?->value,
                'by' => $step->resolvedBy?->name,
                'at' => $step->resolved_at?->toIso8601String(),
                'documentId' => $run->documentVersion !== null && ! $run->documentVersion->isRejected() ? $run->documentVersion->document_id : null,
                'statements' => $run->learnsFromText()
                    ? array_values(array_filter($this->mail->statements($run), fn (array $statement): bool => in_array($statement['review'], ['approved', 'rejected'], true)))
                    : [],
            ];
        }

        return $items;
    }

    private function label(Claim $claim, Contribution $contribution): string
    {
        if ($claim->part === 'text') {
            return (string) __('The email');
        }

        return (string) $contribution->documents
            ->first(fn (Run $run): bool => $run->document_version_id === $claim->part)
            ?->documentVersion
            ?->original_filename;
    }

    /**
     * @param  array<mixed>  $part
     */
    private function fingerprint(array $part): string
    {
        return hash('sha256', (string) json_encode($part));
    }
}
