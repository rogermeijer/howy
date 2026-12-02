<?php

namespace App\Services\Knowledge\Review\Contribution;

use App\Enums\FactStatus;
use App\Models\KnowledgeFact;
use App\Models\Statement;

/**
 * One thing a contribution says that would change the knowledge base, with
 * what Howy suggests to do with it and what a person chose. A choice goes
 * before a suggestion; without either, someone has to choose.
 */
class Claim
{
    public const string ADD = 'add';

    public const string OMIT = 'omit';

    public const string NEW = 'new';

    public const string KEEP = 'keep';

    /** What it contradicts, while that holds. */
    public ?KnowledgeFact $known = null;

    /** The rule of the whole organisation it is an exception to: both hold. */
    public ?KnowledgeFact $rule = null;

    /** The claim of this contribution that says what it contradicts. */
    public ?Claim $rival = null;

    public ?string $explanation = null;

    /** @var 'new'|'known'|null which side of a conflict Howy thinks holds */
    public ?string $holds = null;

    /** What was chosen for another claim against the same known fact. */
    public ?string $adopted = null;

    /** Why Howy would leave it out. */
    public ?string $reason = null;

    /** Left out whatever is chosen: with its section, or because something replaced it. */
    public bool $forced = false;

    /** Shown as the other side of a conflict, not by itself. */
    public bool $hidden = false;

    /**
     * Where else in the contribution the same is said.
     *
     * @var list<Claim>
     */
    public array $also = [];

    public function __construct(
        public readonly Statement|KnowledgeFact $source,
        /** 'text', or the id of the version it is from. */
        public readonly string|int $part,
    ) {}

    public function key(): string
    {
        return ($this->source instanceof Statement ? 's' : 'f').$this->source->id;
    }

    /**
     * The proposed fact that holds it, if there is one already.
     */
    public function factId(): ?int
    {
        return $this->source instanceof Statement ? $this->source->fact_id : $this->source->id;
    }

    public function isConflict(): bool
    {
        return $this->known !== null;
    }

    public function choice(): ?string
    {
        $choice = ($this->source instanceof Statement ? $this->source->choice : $this->source->review_choice) ?? $this->adopted;
        $allowed = $this->isConflict() ? [self::NEW, self::KEEP] : [self::ADD, self::OMIT];

        // Made about something else: a conflict that is none any more, say.
        return in_array($choice, $allowed, true) ? $choice : null;
    }

    public function suggestion(): ?string
    {
        if ($this->isConflict()) {
            return match (true) {
                $this->reason !== null => self::KEEP,
                $this->holds === 'new' => self::NEW,
                $this->holds === 'known' => self::KEEP,
                default => null,
            };
        }

        return $this->reason !== null ? self::OMIT : self::ADD;
    }

    public function decision(): ?string
    {
        return $this->forced ? ($this->isConflict() ? self::KEEP : self::OMIT) : ($this->choice() ?? $this->suggestion());
    }

    /**
     * It goes in; null while someone has to choose.
     */
    public function goesIn(): ?bool
    {
        $decision = $this->decision();

        return $decision === null ? null : in_array($decision, [self::ADD, self::NEW], true);
    }

    /**
     * It would replace something that counts now, not something that waits
     * like itself.
     */
    public function replaces(): bool
    {
        return $this->known !== null && $this->rival === null && $this->known->status !== FactStatus::Proposed && $this->goesIn() === true;
    }
}
