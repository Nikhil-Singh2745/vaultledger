<?php

namespace App\Domain\Webhook\Enums;

enum DeliveryStatus: string
{
    case Pending = 'pending';
    case Delivered = 'delivered';
    case Failed = 'failed';
    case DeadLetter = 'dead_letter';
}
