<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Captured = 'captured';
    case Failed = 'failed';
    case Refunding = 'refunding';
    case Refunded = 'refunded';

    /** The money has arrived at some point, a later message about the charge changes nothing. */
    public function hadMoney(): bool
    {
        return in_array($this, [self::Captured, self::Refunding, self::Refunded], true);
    }
}
