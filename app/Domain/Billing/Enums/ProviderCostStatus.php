<?php

namespace App\Domain\Billing\Enums;

enum ProviderCostStatus: string
{
    case Estimated = 'estimated';
    case Incomplete = 'incomplete';
    case Reconciled = 'reconciled';
}
