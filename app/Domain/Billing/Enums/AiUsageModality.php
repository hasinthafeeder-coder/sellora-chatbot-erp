<?php

namespace App\Domain\Billing\Enums;

enum AiUsageModality: string
{
    case Text = 'text';
    case Image = 'image';
    case Audio = 'audio';
    case Multimodal = 'multimodal';
}
