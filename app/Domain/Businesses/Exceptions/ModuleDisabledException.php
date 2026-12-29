<?php

namespace App\Domain\Businesses\Exceptions;

use App\Domain\Businesses\Enums\BusinessModule;
use RuntimeException;

class ModuleDisabledException extends RuntimeException
{
    public function __construct(public readonly BusinessModule $module)
    {
        parent::__construct($module->label().' is not enabled for this business.');
    }
}
