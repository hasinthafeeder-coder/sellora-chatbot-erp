<?php

namespace App\Domain\Conversations\Enums;

enum MessageVisibility: string
{
    case Customer = 'customer';
    case Internal = 'internal';
}
