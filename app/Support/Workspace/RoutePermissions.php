<?php

namespace App\Support\Workspace;

use App\Domain\Users\Enums\BusinessPermission;

/**
 * The permission every tenant route needs, by route name.
 *
 * EnsureRoutePermission refuses any route in the business.context group that is not
 * listed here, so a new route stays closed until someone decides who may use it.
 */
final class RoutePermissions
{
    /** @var array<string, list<string>> permission value => route names */
    private const MAP = [
        BusinessPermission::WorkspaceAccess->value => [
            'workspace.search',
        ],
        BusinessPermission::ConversationsHandle->value => [
            'inbox.index',
            'conversations',
            'conversations.proof',
            'conversations.show',
            'conversations.claim',
            'conversations.takeover',
            'conversations.resolve',
            'conversations.reopen',
            'conversations.reply',
            'conversations.notes',
            'conversations.resume-ai',
            'api.chat.conversations.store',
            'api.chat.conversations.show',
            'api.chat.conversations.messages.store',
        ],
        BusinessPermission::CustomersManage->value => [
            'customers.index',
            'customers.create',
            'customers.store',
            'customers.show',
            'customers.edit',
            'customers.update',
        ],
        BusinessPermission::CustomersDeactivate->value => [
            'customers.deactivate',
        ],
        BusinessPermission::OrdersWork->value => [
            'sales',
            'sales.show',
            'orders.index',
            'orders.create',
            'orders.store',
            'orders.show',
            'orders.confirm',
            'orders.fulfil',
            'orders.deliveries.store',
            'orders.payments.cod-collect',
            'orders.payments.bank-evidence',
        ],
        BusinessPermission::OrdersCorrect->value => [
            'orders.deliveries.void',
            'orders.deliveries.redeliver',
            'orders.quantity-resolutions.store',
            'orders.return-receipts.store',
            'payments.decide',
            'payments.evidence',
        ],
        BusinessPermission::CatalogView->value => [
            'products.index',
            'products.edit', // Read-only details without catalog.manage.
            'products.image',
            'products.variants.image',
            'categories.index',
            'inventory.index',
            'inventory.show',
        ],
        BusinessPermission::CatalogManage->value => [
            'products.create',
            'products.store',
            'products.update',
            'products.deactivate',
            'products.image.store',
            'products.image.destroy',
            'products.variants.image.store',
            'products.variants.image.destroy',
            'categories.create',
            'categories.store',
            'categories.edit',
            'categories.update',
            'categories.deactivate',
            'inventory.movements.store',
        ],
        BusinessPermission::OperationsManage->value => [
            'delivery-fees.index',
            'delivery-fees.store',
            'delivery-fees.deactivate',
            'suppliers.index',
            'suppliers.create',
            'suppliers.store',
            'suppliers.edit',
            'suppliers.update',
            'suppliers.deactivate',
            'purchases.index',
            'purchases.create',
            'purchases.store',
            'purchases.show',
            'purchases.receive',
            'expenses.index',
            'expenses.create',
            'expenses.store',
            'expenses.edit',
            'expenses.update',
            'expenses.deactivate',
        ],
        BusinessPermission::ReportsView->value => [
            'reports',
            'reports.sales-csv',
            'chatbot.analytics',
        ],
        BusinessPermission::ChatbotManage->value => [
            'chatbot.index',
            'chatbot.activate',
            'chatbot.pause',
            'chatbot.faqs.index',
            'chatbot.faqs.store',
            'chatbot.faqs.update',
            'chatbot.faqs.activate',
            'chatbot.faqs.deactivate',
            'chatbot.faqs.archive',
            'chatbot.faqs.pending.answer',
            'chatbot.faqs.pending.dismiss',
            'follow-ups.settings',
            'follow-ups.settings.update',
        ],
        BusinessPermission::KnowledgeView->value => [
            'chatbot.knowledge.edit',
        ],
        BusinessPermission::KnowledgeManage->value => [
            'chatbot.knowledge.update',
            'chatbot.knowledge.approve',
        ],
        BusinessPermission::IntegrationsView->value => [
            'chatbot.platforms.setup',
            'integrations.commerce.index',
            'integrations.meta-ads.show',
            'integrations.feeder.show',
        ],
        BusinessPermission::IntegrationsManage->value => [
            'chatbot.platforms.whatsapp.manual-connect',
            'chatbot.platforms.whatsapp.embedded-signup',
            'chatbot.connections.disconnect',
            'chatbot.connections.verify',
            'integrations.meta.oauth.start',
            'integrations.meta.oauth.callback',
            'integrations.meta.oauth.select',
            'integrations.meta.oauth.select.submit',
            'integrations.commerce.connect',
            'integrations.commerce.disconnect',
            'integrations.commerce.pull',
            'integrations.meta-ads.connect',
            'integrations.meta-ads.disconnect',
            'integrations.meta-ads.sync',
            'integrations.meta-ads.conversions.dataset',
            'integrations.meta-ads.conversions.verify',
            'integrations.meta-ads.conversions.enable',
            'integrations.meta-ads.conversions.disable',
            'integrations.feeder.connect',
            'integrations.feeder.revoke',
        ],
        BusinessPermission::SettingsManage->value => [
            'settings',
            'settings.update',
        ],
        BusinessPermission::BillingManage->value => [
            'billing.usage',
            'billing.top-up',
            'billing.checkout.subscription',
            'billing.checkout.top-up',
            'billing.checkout.success',
            'billing.checkout.cancel',
            'billing.payhere.create',
            'billing.payhere.start',
            'billing.payhere.return',
            'billing.payhere.cancel',
            'billing.payhere.cancel-auto-renewal',
            'billing.bank-transfer',
            'billing.bank-transfer.store',
            'billing.bank-transfer.slip.store',
            'billing.bank-transfer.slip',
        ],
        BusinessPermission::TeamManage->value => [
            'team.index',
            'team.invitations.store',
            'team.invitations.revoke',
            'team.members.update',
            'team.members.remove',
        ],
    ];

    public static function for(?string $routeName): ?BusinessPermission
    {
        if ($routeName === null || $routeName === '') {
            return null;
        }

        foreach (self::MAP as $permission => $routeNames) {
            if (in_array($routeName, $routeNames, true)) {
                return BusinessPermission::from($permission);
            }
        }

        return null;
    }
}
