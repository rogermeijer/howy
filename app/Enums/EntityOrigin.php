<?php

namespace App\Enums;

/**
 * Who said so: that an entity exists, is recognised by something, relates to
 * another, or that something is about it. A person's word is never overwritten.
 */
enum EntityOrigin: string
{
    case Ai = 'ai';

    /** A domain, an address or a code matched, without a model. */
    case Identifier = 'identifier';

    case Manual = 'manual';

    /** Loaded from another system. */
    case Integration = 'integration';
}
