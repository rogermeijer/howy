<?php

namespace App\Services\Knowledge\Entities;

use App\Enums\EntityOrigin;
use App\Enums\FactStatus;
use App\Enums\MentionAnswer;
use App\Enums\RunStepType;
use App\Enums\StepStatus;
use App\Models\DocumentSection;
use App\Models\DocumentSource;
use App\Models\DocumentVersion;
use App\Models\Email;
use App\Models\Entity;
use App\Models\EntityMention;
use App\Models\EntityMentionTarget;
use App\Models\KnowledgeFact;
use App\Models\Run;
use App\Models\RunStep;
use App\Services\Knowledge\Ai\Agents\EntityLinker;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\KnowledgeLanguage;
use App\Services\Knowledge\Profile\KnowledgeProfileWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Which client, project and so on a document and its facts are about. For one
 * that waits that is filled in on the check page; one that is published
 * already gets only what is sure, since nobody looks at it again.
 */
class DocumentEntities
{
    public function __construct(
        private readonly AiGateway $ai,
        private readonly EntityCandidates $candidates,
        private readonly MentionReading $reading,
        private readonly EntityMentions $mentions,
        private readonly EntityLinks $links,
        private readonly KnowledgeProfileWriter $profiles,
    ) {}

    public function enabled(): bool
    {
        return EntityAwareness::enabled() && $this->ai->enabled();
    }

    /**
     * One request for the whole document: whose it is, and which sections are
     * about someone else. A fact is about what its section is about, and that
     * is what the document is about unless the section was named: asked fact
     * by fact, not one ever came out elsewhere, at a line of output each.
     *
     * @return array<string, mixed>
     */
    public function recognise(DocumentVersion $version, Run $run): array
    {
        $facts = KnowledgeFact::query()
            ->where('document_version_id', $version->id)
            ->when(! $version->isApproved(), fn (Builder $query) => $query->where('status', FactStatus::Proposed))
            ->when($version->isApproved(), fn (Builder $query) => $query->whereNotIn('status', FactStatus::gone()))
            ->orderBy('id')
            ->get();

        $sections = DocumentSection::query()->with('summary')->where('document_version_id', $version->id)->orderBy('ordinal')->get();
        $text = implode("\n", [$version->document->title, $version->original_filename, $version->summary->text ?? '', $this->mails($version), ...$facts->pluck('statement')->all()]);
        $prompt = EntityPrompt::for(fn (): array => $this->candidates->forVersion($version), $text);

        if ($prompt === null) {
            return ['mentions' => 0, 'facts' => 0];
        }

        $context = $this->context($version, $sections->all(), $prompt);
        $ordinals = $sections->pluck('ordinal', 'id');
        $hash = hash('sha256', implode("\n", [
            (new EntityLinker)->instructions(),
            $this->ai->modelFor('entity_link'),
            // What a person filled in while it waited is not what is linked here.
            $version->isApproved() ? 'published' : 'waiting',
            $context,
            $facts->map(fn (KnowledgeFact $fact): string => $fact->id.':'.($ordinals[$fact->section_id] ?? ''))->implode(','),
        ]));

        if ($version->isApproved() && ($kept = $this->readBefore($run, $hash)) !== null) {
            return $kept;
        }

        $this->forget($version);

        $result = $this->ai->structured(new EntityLinker, $context, 'entity_link', $version);

        /** @var array<string, MentionDraft|null> $drafts */
        $drafts = [];
        $map = $this->merge($drafts, $this->reading->resolve((array) ($result['mentions'] ?? []), $prompt));
        $name = fn (mixed $ids): array => array_values(array_unique(array_filter(array_map(fn (mixed $id): ?string => is_string($id) ? ($map[$id] ?? null) : null, (array) $ids))));

        $ofDocument = $name($result['document_about'] ?? []);
        $ofSection = [];

        foreach ((array) ($result['sections'] ?? []) as $item) {
            $section = is_array($item) ? $sections->firstWhere('ordinal', (int) substr((string) ($item['id'] ?? ''), 1)) : null;

            if ($section !== null && preg_match('/^S\d+$/', (string) $item['id']) === 1) {
                $ofSection[$section->id] = $name($item['about'] ?? []);
            }
        }

        $about = [];

        foreach ($facts as $fact) {
            $about[$fact->id] = $ofSection[(int) $fact->section_id] ?? $ofDocument;
        }

        [$ofDocument, $about] = $this->withoutRoles($drafts, $ofDocument, $about);

        return [
            ...($version->isApproved()
                ? $this->linkCertain($version, $facts->all(), $drafts, $ofDocument, $about)
                : $this->write($version, $run, $facts->all(), $drafts, $ofDocument, $about)),
            'input_hash' => $hash,
        ];
    }

    /**
     * A published version processed again, with nothing changed that the
     * answer depends on (its text, its facts, the mails, who is known): what
     * the run before linked stands, and nothing is asked. One that waits is
     * asked about every time: its names are put before a person per run.
     *
     * @return array<string, mixed>|null
     */
    private function readBefore(Run $run, string $hash): ?array
    {
        $step = $run->previous_run_id === null ? null : RunStep::query()
            ->where('run_id', $run->previous_run_id)
            ->where('step', RunStepType::Entities)
            ->where('status', StepStatus::Succeeded)
            ->first();

        if ($step === null || ($step->meta['input_hash'] ?? null) !== $hash) {
            return null;
        }

        return [
            'mentions' => (int) ($step->meta['mentions'] ?? 0),
            'facts' => (int) ($step->meta['facts'] ?? 0),
            'input_hash' => $hash,
            'reason' => (string) __('Nothing changed since it was last looked at: what it is about stands.'),
        ];
    }

    /**
     * A role is nobody by itself: what is said of it is about whoever the
     * document is about. In one that is about nobody it names, the role is
     * all there is to ask about.
     *
     * @param  array<string, MentionDraft|null>  $drafts
     * @param  array<int, string>  $ofDocument
     * @param  array<int, list<string>>  $about  by fact id
     * @return array{0: array<int, string>, 1: array<int, list<string>>}
     */
    private function withoutRoles(array $drafts, array $ofDocument, array $about): array
    {
        $isRole = fn (string $id): bool => ($drafts[$id] ?? null)?->role === true;
        $named = array_values(array_filter($ofDocument, fn (string $id): bool => ! $isRole($id)));

        if ($named === []) {
            return [$ofDocument, $about];
        }

        return [$named, array_map(function (array $ids) use ($isRole, $named): array {
            $others = array_values(array_filter($ids, fn (string $id): bool => ! $isRole($id)));

            return $others === [] && $ids !== [] ? $named : $others;
        }, $about)];
    }

    /**
     * What the document as a whole is about, as it counts now: for whoever
     * judges whether it belongs here.
     *
     * @return list<array{name: string, is: string, reason: string|null}>
     */
    public function ties(DocumentVersion $version): array
    {
        $ties = [];

        foreach ($version->entityLinks()->with('entity.type')->get() as $link) {
            $ties[] = ['name' => $link->entity->name, 'is' => $link->entity->type->name, 'reason' => null];
        }

        foreach ($version->mentionTargets()->with(['mention.entity.type', 'mention.type', 'mention.chosenType'])->get() as $target) {
            $mention = $target->mention;
            $type = $mention->entity->type ?? $mention->chosenType ?? $mention->type;

            if ($mention->answer?->isEntity() === true && $type !== null) {
                $ties[] = [
                    'name' => $mention->name(),
                    'is' => $type->name.($mention->answer === MentionAnswer::New ? ' (new)' : ''),
                    'reason' => $mention->reason,
                ];
            }
        }

        return $ties;
    }

    /**
     * @param  list<KnowledgeFact>|array<int, KnowledgeFact>  $facts
     * @param  array<string, MentionDraft|null>  $drafts
     * @param  array<int, string>  $ofDocument
     * @param  array<int, list<string>>  $about  by fact id
     * @return array{mentions: int, facts: int}
     */
    private function write(DocumentVersion $version, Run $run, array $facts, array $drafts, array $ofDocument, array $about): array
    {
        $written = [];
        $record = function (string $id) use (&$written, $drafts, $run): ?EntityMention {
            $draft = $drafts[$id] ?? null;

            return $draft === null ? null : ($written[$id] ??= $this->mentions->record($run, $draft));
        };
        $linked = 0;

        foreach ($ofDocument as $id) {
            $mention = $record($id);

            if ($mention !== null) {
                $this->mentions->about($mention, $version);
            }
        }

        foreach ($facts as $fact) {
            // What a person said of it stands.
            if ($fact->entityLinks()->where('origin', EntityOrigin::Manual)->exists()) {
                continue;
            }

            foreach ($about[$fact->id] ?? [] as $id) {
                $mention = $record($id);

                if ($mention !== null) {
                    $this->mentions->about($mention, $fact);
                    $linked++;
                }
            }
        }

        return ['mentions' => count($written), 'facts' => $linked];
    }

    /**
     * @param  list<KnowledgeFact>|array<int, KnowledgeFact>  $facts
     * @param  array<string, MentionDraft|null>  $drafts
     * @param  array<int, string>  $ofDocument
     * @param  array<int, list<string>>  $about  by fact id
     * @return array{mentions: int, facts: int}
     */
    private function linkCertain(DocumentVersion $version, array $facts, array $drafts, array $ofDocument, array $about): array
    {
        $entityOf = function (string $id) use ($drafts): ?int {
            $draft = $drafts[$id] ?? null;

            return $draft?->certain === true && $draft->suggestion === MentionAnswer::Existing ? $draft->entityId : null;
        };
        $linked = 0;
        $seen = [];

        foreach ([[$version, $ofDocument], ...array_map(fn (KnowledgeFact $fact): array => [$fact, $about[$fact->id] ?? []], $facts)] as [$target, $ids]) {
            foreach ($ids as $id) {
                $entity = $entityOf($id) === null ? null : ($seen[$id] ??= Entity::query()->find($entityOf($id)));

                // Not what a person said it is not about.
                if ($entity !== null && ! $this->links->denied($entity->id, $target)) {
                    $this->links->link($entity, $target, EntityOrigin::Ai);
                    $linked++;
                }
            }
        }

        return ['mentions' => count($seen), 'facts' => $linked];
    }

    /**
     * Named twice under different ids, a name is one.
     *
     * @param  array<string, MentionDraft|null>  $drafts
     * @param  array<string, MentionDraft|null>  $new
     * @return array<string, string> what each new id is called from here on
     */
    private function merge(array &$drafts, array $new): array
    {
        $map = [];

        foreach ($new as $id => $draft) {
            if ($draft === null) {
                continue;
            }

            $same = array_find_key($drafts, fn (?MentionDraft $known): bool => $known !== null && EntityNames::normalize($known->mention) === EntityNames::normalize($draft->mention));

            if ($same !== null) {
                $map[$id] = $same;

                continue;
            }

            $key = 'M'.(count($drafts) + 1);
            $drafts[$key] = $draft;
            $map[$id] = $key;
        }

        return $map;
    }

    /**
     * @param  array<int, DocumentSection>  $sections
     */
    private function context(DocumentVersion $version, array $sections, EntityPrompt $prompt): string
    {
        // By their place in the document, not their id: processed again, the
        // sections are new rows and the request is the same.
        $outline = implode("\n", array_map(fn (DocumentSection $section): string => "- [S{$section->ordinal}] ".($section->heading_path ?: '(introduction)').': '.($section->summary->text ?? ''), $sections));
        $mails = $this->mails($version);
        $about = $this->profiles->text();

        return implode("\n\n", array_filter([
            KnowledgeLanguage::instruction(),
            $about === null ? null : "<knowledge_base>\n".EntityPrompt::mask($about)."\n</knowledge_base>",
            $prompt->blocks(),
            $mails === '' ? null : "<mails>\n{$mails}\n</mails>",
            '<document title="'.e(EntityPrompt::mask($version->document->title)).'" file="'.e(EntityPrompt::mask($version->original_filename))."\">\n"
                .'Summary: '.EntityPrompt::mask($version->summary->text ?? '–')."\n\nSections:\n"
                .EntityPrompt::mask(Str::limit($outline, (int) config('knowledge.fit.outline_max_chars'), '…'))."\n</document>",
        ]));
    }

    /**
     * What was written along with it, without addresses.
     */
    private function mails(DocumentVersion $version): string
    {
        return DocumentSource::query()
            ->with('email')
            ->where('document_version_id', $version->id)
            ->orderBy('id')
            ->get()
            ->pluck('email')
            ->filter()
            ->unique('id')
            ->take(3)
            ->map(fn (Email $email): string => '<mail subject="'.e(EntityPrompt::mask((string) $email->subject))."\">\n"
                .EntityPrompt::mask(Str::limit(trim((string) ($email->content_text ?? $email->body_text ?? $email->snippet)), (int) config('knowledge.entities.mail_context_chars')))."\n</mail>")
            ->implode("\n");
    }

    /**
     * Looked at again: what was filled in before goes. What a person said of a
     * name is taken over by the mention that comes in its place.
     */
    private function forget(DocumentVersion $version): void
    {
        EntityMentionTarget::query()
            ->where(fn (Builder $query) => $query
                ->where('document_version_id', $version->id)
                ->orWhereIn('knowledge_fact_id', KnowledgeFact::query()->where('document_version_id', $version->id)->select('id')))
            ->delete();
    }
}
