<?php

namespace App\Policies;

use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Users\Enums\BusinessPermission;
use App\Models\User;

class PlatformConnectionPolicy extends BusinessScopedPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->allows($user, BusinessPermission::IntegrationsView);
    }

    public function view(User $user, PlatformConnection $connection): bool
    {
        return $this->allowsFor($user, BusinessPermission::IntegrationsView, $connection->business_id);
    }

    public function connect(User $user): bool
    {
        return $this->allows($user, BusinessPermission::IntegrationsManage);
    }

    public function manage(User $user, PlatformConnection $connection): bool
    {
        return $this->allowsFor($user, BusinessPermission::IntegrationsManage, $connection->business_id);
    }

    public function disconnect(User $user, PlatformConnection $connection): bool
    {
        return $this->manage($user, $connection);
    }
}
