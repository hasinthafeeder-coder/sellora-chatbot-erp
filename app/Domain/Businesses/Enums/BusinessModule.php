<?php

namespace App\Domain\Businesses\Enums;

/**
 * Tenant modules a platform admin can enable or disable per business.
 *
 * Module access is separate from billing: a subscription never enables a module,
 * and an enabled module does not bypass subscription/AI-eligibility checks.
 *
 * Default (no stored row): modules that existed before entitlements are enabled
 * so existing businesses keep their behaviour; modules not built yet are disabled.
 * Shared core (dashboard, products, categories, orders, sales, customers, delivery
 * fees, settings, billing) is never gated by a module.
 */
enum BusinessModule: string
{
    case Chatbot = 'chatbot';
    case Erp = 'erp';
    case Crm = 'crm';
    case MetaAdsManager = 'meta_ads_manager';
    case CommentModeration = 'comment_moderation';
    case FeederIntegration = 'feeder_integration';

    public function label(): string
    {
        return match ($this) {
            self::Chatbot => 'Chatbot',
            self::Erp => 'ERP',
            self::Crm => 'CRM',
            self::MetaAdsManager => 'Meta Ads Manager',
            self::CommentModeration => 'Comment Moderation',
            self::FeederIntegration => 'Feeder ERP integration',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Chatbot => 'AI sales assistant, WhatsApp/Messenger/Instagram connections, conversations inbox, FAQ learning and follow-ups.',
            self::Erp => 'Back-office: inventory, purchases, suppliers, expenses and reports. Products, orders and customers stay available as shared core.',
            self::Crm => 'Customer relationship management (not built yet).',
            self::MetaAdsManager => 'Meta ad account connection, ads spend sync (read-only) and opt-in delivered-order conversion events (Conversions API).',
            self::CommentModeration => 'Social comment moderation (not built yet).',
            self::FeederIntegration => 'Read-only Feeder ERP catalogue connection.',
        };
    }

    public function defaultEnabled(): bool
    {
        return match ($this) {
            self::Chatbot, self::Erp, self::MetaAdsManager, self::FeederIntegration => true,
            self::Crm, self::CommentModeration => false,
        };
    }

    public function isAvailable(): bool
    {
        return ! in_array($this, [self::Crm, self::CommentModeration], true);
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(fn (self $m): string => $m->value, self::cases());
    }
}
