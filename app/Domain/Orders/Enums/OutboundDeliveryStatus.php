<?php

namespace App\Domain\Orders\Enums;

enum OutboundDeliveryStatus: string
{
    case Disabled = 'disabled';
    case Pending = 'pending';
    case Failed = 'failed';
    case Sent = 'sent';
}
