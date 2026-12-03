<?php

namespace App\Domain\Fulfilment\Enums;

enum FulfilmentBatchStatus: string
{
    /** Batch created; stock issue for its lines not yet finished. */
    case Open = 'open';

    /** All lines issued through Inventory in the same transaction. */
    case Completed = 'completed';
}
