<?php

namespace App\Services\Knowledge\Actions;

use App\Enums\Locale;
use App\Enums\RunOutcome;
use App\Enums\RunStepType;
use App\Facades\Tenancy;
use App\Models\Answer;
use App\Models\Entity;
use App\Models\Run;
use App\Services\Knowledge\Ai\Agents\QuestionAnswerer;
use App\Services\Knowledge\Ai\AiGateway;
use App\Services\Knowledge\Entities\EntityRelations;
use App\Services\Knowledge\Search\FactHit;
use App\Services\Knowledge\Search\KnowledgeSearch;
use App\Services\Knowledge\Search\Passage;
use App\Services\Knowledge\Search\SearchQuery;
use App\Services\Knowledge\Search\SearchResult;
use App\Services\Runs\RunRecorder;
use Illuminate\Database\Eloquent\Model;

/**
 * Answers a question from the knowledge base, and from nothing else. It knows
 * nothing of who asked or how: what set the run off gets the answer to them.
 *
 * Asked about a client or project, it looks at what is known of those, of what
 * shares its knowledge with them, and of the whole organisation; and at nothing
 * else. Asked about nothing in particular it looks at everything, and is told
 * what each source is about.
 *
 * Answered once: a run that comes back here, because getting the answer to
 * whoever asked went wrong, keeps the answer it has.
 *
 * @phpstan-import-type Citation from Answer
 */
class AnswerQuestion
{
    public function __construct(
        private readonly AiGateway $ai,
        private readonly KnowledgeSearch $search,
        private readonly RunRecorder $steps,
        private readonly EntityRelations $relations,
    ) {}

    /**
     * @param  Model|null  $subject  what the question came in with, for the usage records
     */
    public function answer(Run $run, Answer $answer, string $locale, ?Model $subject = null): RunOutcome
    {
        if ($run->outcome !== null) {
            return $run->outcome;
        }

        $result = new SearchResult([], [], 0, false);

        $this->steps->run($run, RunStepType::Search, function () use ($answer, $locale, &$result): array {
            $result = $this->search->search(new SearchQuery(
                $answer->question,
                maxTokens: (int) config('knowledge.mail.answer_max_tokens'),
                language: (Locale::tryFrom($locale) ?? Tenancy::account()->locale)->searchConfiguration(),
                entityIds: $answer->entity_ids === null ? null : [...$answer->entity_ids, ...$this->relations->sharing($answer->entity_ids)],
            ));

            return ['facts' => count($result->facts), 'passages' => count($result->passages)];
        });

        $sources = $this->sources($result);
        $answer->update(['considered' => $this->unique(array_column($sources, 'citation'))]);

        if ($sources === []) {
            return $this->settle($run, RunOutcome::NotFound);
        }

        $outcome = RunOutcome::NotFound;

        $this->steps->run($run, RunStepType::Answer, function () use ($answer, $sources, $locale, $subject, &$outcome): array {
            $about = $this->about($answer);
            $entities = $about !== [] || array_any($sources, fn (array $source): bool => $source['about'] !== []);
            $response = $this->ai->structured(new QuestionAnswerer($entities), $this->prompt($answer->question, $sources, $locale, $entities, $about), 'mail_answer', $subject);
            $text = trim((string) ($response['answer'] ?? ''));
            $reasoning = trim((string) ($response['reasoning'] ?? '')) ?: null;

            if (($response['answered'] ?? false) !== true || $text === '') {
                $answer->update(['reasoning' => $reasoning]);

                return ['answered' => false];
            }

            /** @var list<string> $cited */
            $cited = array_values(array_filter((array) ($response['sources'] ?? []), 'is_string'));
            $confidence = max(0, min(1, (float) ($response['confidence'] ?? 0)));

            $answer->update([
                'answer' => $text,
                'confidence' => $confidence,
                'gaps' => trim((string) ($response['missing'] ?? '')) ?: null,
                'reasoning' => $reasoning,
                'citations' => $this->unique(array_map(
                    fn (string $id): array => $sources[$id]['citation'],
                    array_values(array_filter($cited, fn (string $id): bool => isset($sources[$id]))),
                )),
            ]);

            // Only an answer Howy is sure enough of goes out; a less sure one
            // is kept, for the people in the conversation to judge.
            $outcome = $confidence >= (float) config('knowledge.mail.answer_min_confidence') ? RunOutcome::Answered : RunOutcome::Unsure;

            return ['answered' => true, 'confidence' => $confidence];
        });

        return $this->settle($run, $outcome);
    }

    private function settle(Run $run, RunOutcome $outcome): RunOutcome
    {
        $run->update(['outcome' => $outcome]);

        return $outcome;
    }

    /**
     * What the question is about, by name.
     *
     * @return list<string>
     */
    private function about(Answer $answer): array
    {
        return array_values(Entity::query()->whereKey($answer->entity_ids ?? [])->orderBy('id')->pluck('name')->all());
    }

    /**
     * @return array<string, array{text: string, citation: Citation, about: list<string>}>
     */
    private function sources(SearchResult $result): array
    {
        $sources = [];

        foreach ($result->facts as $index => $fact) {
            $sources['F'.($index + 1)] = ['text' => $fact->statement, 'citation' => $this->factCitation($fact), 'about' => array_values($fact->entities)];
        }

        foreach ($result->passages as $index => $passage) {
            $sources['S'.($index + 1)] = ['text' => $passage->text, 'citation' => $this->passageCitation($passage), 'about' => array_values($passage->entities)];
        }

        return $sources;
    }

    /**
     * @param  array<string, array{text: string, citation: Citation, about: list<string>}>  $sources
     * @param  bool  $entities  say what each source is about
     * @param  list<string>  $about  what the question is about
     */
    private function prompt(string $question, array $sources, string $locale, bool $entities, array $about): string
    {
        $blocks = [];

        foreach ($sources as $id => $source) {
            $of = match (true) {
                ! $entities => '',
                $source['about'] === [] => ' scope="company"',
                default => ' about="'.e(implode(', ', $source['about'])).'"',
            };

            $blocks[] = "<source id=\"{$id}\" title=\"".e($source['citation']['title'])."\"{$of}>\n{$source['text']}\n</source>";
        }

        $asked = $about === [] ? '' : ' about="'.e(implode(', ', $about)).'"';

        return 'Answer in: '.(Locale::tryFrom($locale)?->label() ?? $locale)."\n\n<question{$asked}>\n{$question}\n</question>\n\n".implode("\n\n", $blocks);
    }

    /**
     * @return Citation
     */
    private function passageCitation(Passage $passage): array
    {
        return [
            'type' => 'document',
            'id' => $passage->documentId,
            'title' => $passage->documentTitle,
            'section_id' => $passage->sectionId,
            'heading_path' => $passage->headingPath !== '' ? $passage->headingPath : null,
            'page' => $passage->pageFrom,
            ...$this->of($passage->entities),
        ];
    }

    /**
     * @return Citation
     */
    private function factCitation(FactHit $fact): array
    {
        if ($fact->emailId !== null) {
            return ['type' => 'email', 'id' => $fact->emailId, 'title' => (string) $fact->emailSubject, 'section_id' => null, 'heading_path' => null, 'page' => null, ...$this->of($fact->entities)];
        }

        return [
            'type' => 'document',
            'id' => (int) $fact->documentId,
            'title' => (string) $fact->documentTitle,
            'section_id' => $fact->sectionId,
            'heading_path' => $fact->headingPath,
            'page' => $fact->pageFrom,
            ...$this->of($fact->entities),
        ];
    }

    /**
     * @param  array<int, string>  $entities
     * @return array{about?: list<string>}
     */
    private function of(array $entities): array
    {
        return $entities === [] ? [] : ['about' => array_values($entities)];
    }

    /**
     * One citation per place: two passages of one section cite it once, with
     * all it is about.
     *
     * @param  list<Citation>  $citations
     * @return list<Citation>
     */
    private function unique(array $citations): array
    {
        $unique = [];

        foreach ($citations as $citation) {
            $place = $citation['type'].':'.$citation['id'].':'.($citation['section_id'] ?? '');
            $about = array_values(array_unique([...($unique[$place]['about'] ?? []), ...($citation['about'] ?? [])]));
            $unique[$place] = [...($unique[$place] ?? $citation), ...($about === [] ? [] : ['about' => $about])];
        }

        return array_values($unique);
    }
}
