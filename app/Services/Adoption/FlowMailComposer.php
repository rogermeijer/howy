<?php

namespace App\Services\Adoption;

use App\Enums\MailLinkPurpose;
use App\Enums\OutboundMailKind;
use App\Enums\SenderAccess;
use App\Enums\StatementReviewStatus;
use App\Enums\StatementVerdict;
use App\Facades\Tenancy;
use App\Mail\Content\MailContent;
use App\Mail\Content\MailRenderer;
use App\Mail\Content\RenderedMail;
use App\Mail\Flow\FlowMails;
use App\Mail\Flow\FlowRecipient;
use App\Models\Colleague;
use App\Models\Email;
use App\Models\Statement;
use App\Services\Mail\MailLinks;
use Illuminate\Support\Traits\Localizable;
use InvalidArgumentException;

/**
 * One of Howy's own mails, written for one colleague: in their language (a
 * member's own, else the account's), saying only what their access on their
 * home mailbox allows.
 */
class FlowMailComposer
{
    use Localizable;

    public function __construct(
        private readonly FlowMails $flow,
        private readonly MailRenderer $renderer,
        private readonly MailLinks $links,
    ) {}

    /**
     * Whether this is one of Howy's own mails to a colleague it writes. The
     * thanks for a first contribution also needs the mail it thanks for.
     */
    public static function writes(OutboundMailKind $kind): bool
    {
        return $kind->isFlow();
    }

    /**
     * Their language: a member's own, else the account's.
     */
    public function localeFor(Colleague $colleague): string
    {
        return $colleague->user?->locale->value ?? Tenancy::account()->locale->value;
    }

    public function compose(Colleague $colleague, OutboundMailKind $kind, ?Email $about = null, ?string $unsubscribeUrl = null): RenderedMail
    {
        $home = $colleague->homeMailbox;
        $to = new FlowRecipient(
            $colleague->name,
            $home?->access($colleague->email) ?? SenderAccess::Ignore,
            Tenancy::account()->name,
            (string) $home?->email_address,
            $unsubscribeUrl,
        );
        $locale = $this->localeFor($colleague);

        return $this->withLocale($locale, fn (): RenderedMail => $this->renderer->render(match ($kind) {
            OutboundMailKind::Welcome => $this->flow->welcome($to),
            OutboundMailKind::HowItWorks => $this->flow->howItWorks($to),
            OutboundMailKind::Nudge => $this->flow->nudge($to),
            OutboundMailKind::FirstSave => $this->firstSave(
                $to,
                $about ?? throw new InvalidArgumentException('A thanks for a contribution needs the mail it came in.'),
                $this->links->url(MailLinkPurpose::Review, $about->id, $colleague->email, $locale),
            ),
            default => throw new InvalidArgumentException("[{$kind->value}] is not a flow mail of its own."),
        }));
    }

    /**
     * What the mail added, as Howy wrote it down: its new statements, none an
     * admin turned down, with the page to look them over and adjust them.
     */
    private function firstSave(FlowRecipient $to, Email $about, string $reviewUrl): MailContent
    {
        $added = ($about->learnRun->statements ?? collect())
            ->whereIn('verdict', StatementVerdict::adding())
            ->reject(fn (Statement $statement): bool => in_array($statement->review, [StatementReviewStatus::Rejected, StatementReviewStatus::Replaced], true));

        return $this->flow->firstSave($to, trim((string) $about->subject), array_values($added->pluck('statement')->all()), $added->contains(fn (Statement $statement): bool => $statement->isPending() || $statement->hasOpenRequest()), $reviewUrl);
    }
}
