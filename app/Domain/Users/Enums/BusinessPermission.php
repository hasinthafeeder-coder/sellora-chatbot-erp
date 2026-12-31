<?php

namespace App\Domain\Users\Enums;

/**
 * What a member may do inside one business. Which role holds which permission is
 * defined only in BusinessRole (SELLORA_BUSINESS_RULES_V1 §4).
 *
 * Each value is also a Gate ability, so it works with authorize() and @can.
 */
enum BusinessPermission: string
{
    case WorkspaceAccess = 'workspace.access';
    case ConversationsHandle = 'conversations.handle';
    case CustomersManage = 'customers.manage';
    case CustomersDeactivate = 'customers.deactivate';

    /** Create, confirm, fulfil, record delivery, record COD or bank evidence. */
    case OrdersWork = 'orders.work';

    /** Decide payments, correct deliveries, resolve quantities. */
    case OrdersCorrect = 'orders.correct';

    /** Products, categories and stock, without cost prices. */
    case CatalogView = 'catalog.view';
    case CatalogManage = 'catalog.manage';

    /** Delivery fees, suppliers, purchases and expenses. */
    case OperationsManage = 'operations.manage';

    /** Reports, sales CSV and chatbot analytics. */
    case ReportsView = 'reports.view';

    /** FAQs, follow-ups, activate and pause. */
    case ChatbotManage = 'chatbot.manage';

    /** Business knowledge contains the bank details shown to customers. */
    case KnowledgeView = 'knowledge.view';
    case KnowledgeManage = 'knowledge.manage';

    /** Messaging channels, stores, ads and Feeder. */
    case IntegrationsView = 'integrations.view';
    case IntegrationsManage = 'integrations.manage';

    case SettingsManage = 'settings.manage';
    case BillingManage = 'billing.manage';
    case TeamManage = 'team.manage';
}
