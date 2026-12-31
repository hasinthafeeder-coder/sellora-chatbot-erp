<?php

namespace App\Domain\Users\Enums;

/**
 * Locked role matrix (SELLORA_BUSINESS_RULES_V1 §4). A stored role that is not one
 * of these cases grants nothing.
 */
enum BusinessRole: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Agent = 'agent';

    public function label(): string
    {
        return match ($this) {
            self::Owner => 'Owner',
            self::Manager => 'Manager',
            self::Agent => 'Agent',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Owner => 'Full access, including billing, settings, integrations and the team.',
            self::Manager => 'Runs daily operations, approves payments and sees reports. No billing, settings, integrations or team changes.',
            self::Agent => 'Handles conversations, customers and orders. Sees products and stock without cost prices.',
        };
    }

    /**
     * Roles the owner may give to others. Each business has one owner and ownership
     * transfer is not supported.
     *
     * @return list<self>
     */
    public static function assignable(): array
    {
        return [self::Manager, self::Agent];
    }

    public function allows(BusinessPermission $permission): bool
    {
        return $this === self::Owner || in_array($permission, $this->permissions(), true);
    }

    /**
     * @return list<BusinessPermission>
     */
    private function permissions(): array
    {
        $agent = [
            BusinessPermission::WorkspaceAccess,
            BusinessPermission::ConversationsHandle,
            BusinessPermission::CustomersManage,
            BusinessPermission::OrdersWork,
            BusinessPermission::CatalogView,
        ];

        return match ($this) {
            self::Owner => BusinessPermission::cases(),
            self::Manager => [
                ...$agent,
                BusinessPermission::CustomersDeactivate,
                BusinessPermission::OrdersCorrect,
                BusinessPermission::CatalogManage,
                BusinessPermission::OperationsManage,
                BusinessPermission::ReportsView,
                BusinessPermission::ChatbotManage,
                BusinessPermission::KnowledgeView,
                BusinessPermission::IntegrationsView,
            ],
            self::Agent => $agent,
        };
    }
}
