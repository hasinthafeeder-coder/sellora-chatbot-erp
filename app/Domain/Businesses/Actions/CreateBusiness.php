<?php

namespace App\Domain\Businesses\Actions;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;

class CreateBusiness
{
    public function __construct(
        private BusinessService $businesses,
    ) {}

    /**
     * Create a business and attach the authenticated creator as a member.
     *
     * @param  array{name: string, slug?: string, currency?: string, timezone?: string, is_active?: bool}  $attributes
     * @param  string  $creatorRole  Locked Sellora role value (not inventing defaults — caller must supply).
     */
    public function handle(User $creator, array $attributes, string $creatorRole): Business
    {
        return $this->businesses->createWithMembership($creator, $attributes, $creatorRole);
    }
}
