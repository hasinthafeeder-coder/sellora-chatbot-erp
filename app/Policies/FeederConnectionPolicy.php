<?php

namespace App\Policies;

use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class FeederConnectionPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::IntegrationsView);
    }

    public function view(User $user, FeederConnection $connection): bool
    {
        return $this->allowsFor($user, BusinessPermission::IntegrationsView, $connection->business_id);
    }

    public function connect(User $user): bool
    {
        return $this->allows($user, BusinessPermission::IntegrationsManage);
    }

    public function revoke(User $user, FeederConnection $connection): bool
    {
        return $this->allowsFor($user, BusinessPermission::IntegrationsManage, $connection->business_id);
    }
}
