<?php

namespace App\Domain\Billing\Enums;

enum UsageProcessingOutcome: string
{
    case Recorded = 'recorded';
    case SkippedNoPlan = 'skipped_no_plan';
    case SkippedIneligible = 'skipped_ineligible';
    case SkippedInactivePlan = 'skipped_inactive_plan';
    case Reversed = 'reversed';
    case Adjusted = 'adjusted';
}
