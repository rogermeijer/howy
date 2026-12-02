<?php

namespace App\Enums;

/**
 * Why a mail Howy read led to an action, or not (EmailReading::$decisions).
 */
enum DecisionReason: string
{
    case AskedToHowy = 'asked_to_howy';
    case AskedToOthers = 'asked_to_others';
    case SenderNotAnswered = 'sender_not_answered';
    case NothingAsked = 'nothing_asked';
    case TellsSomething = 'tells_something';
    case SenderNotLearnedFrom = 'sender_not_learned_from';
    case NothingToLearn = 'nothing_to_learn';
    case HistoryTooLong = 'history_too_long';

    public function label(): string
    {
        return match ($this) {
            self::AskedToHowy => __('A question to Howy.'),
            self::AskedToOthers => __('A question to others: Howy was only copied.'),
            self::SenderNotAnswered => __('Howy only learns from this sender.'),
            self::NothingAsked => __('Nothing was asked.'),
            self::TellsSomething => __('It tells something the knowledge base should know.'),
            self::SenderNotLearnedFrom => __('Howy only answers this sender.'),
            self::NothingToLearn => __('Nothing to add to the knowledge base.'),
            self::HistoryTooLong => __('The thread was too long to read as an email, so it was filed as a document.'),
        };
    }
}
