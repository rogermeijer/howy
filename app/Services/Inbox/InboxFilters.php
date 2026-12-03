<?php

namespace App\Services\Inbox;

use App\Enums\InboxSource;
use App\Enums\RunKind;
use App\Enums\RunStatus;
use App\Enums\RunTrigger;
use Illuminate\Http\Request;

/**
 * What the inbox is narrowed to. The client or project is an id the scoped
 * query looks up, never trusted further than that.
 */
final readonly class InboxFilters
{
    public const string ORGANISATION = 'organisation';

    public function __construct(
        public ?RunStatus $status = null,
        public ?RunKind $kind = null,
        public ?RunTrigger $trigger = null,
        public ?InboxSource $source = null,
        /** An entity id, self::ORGANISATION for what is about nothing in particular, or null. */
        public int|string|null $about = null,
        /** Also what led to nothing: mail Howy left alone and runs without an outcome. */
        public bool $all = false,
    ) {}

    public static function from(Request $request): self
    {
        $about = $request->string('about')->toString();

        return new self(
            status: RunStatus::tryFrom($request->string('status')->toString()),
            kind: RunKind::tryFrom($request->string('kind')->toString()),
            trigger: RunTrigger::tryFrom($request->string('trigger')->toString()),
            source: InboxSource::tryFrom($request->string('source')->toString()),
            about: $about === self::ORGANISATION ? $about : (ctype_digit($about) ? (int) $about : null),
            all: $request->boolean('all'),
        );
    }

    public function withStatus(RunStatus $status): self
    {
        return new self($status, $this->kind, $this->trigger, $this->source, $this->about, $this->all);
    }

    /**
     * What the page shows of them.
     *
     * @return array{status: string|null, kind: string|null, trigger: string|null, source: string|null, about: string|null, all: bool}
     */
    public function toArray(): array
    {
        return [
            'status' => $this->status?->value,
            'kind' => $this->kind?->value,
            'trigger' => $this->trigger?->value,
            'source' => $this->source?->value,
            'about' => $this->about === null ? null : (string) $this->about,
            'all' => $this->all,
        ];
    }
}
