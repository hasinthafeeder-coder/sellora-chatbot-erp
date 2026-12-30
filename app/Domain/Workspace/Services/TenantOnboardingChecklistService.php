<?php

namespace App\Domain\Workspace\Services;

use App\Domain\Billing\Services\AiUsageEligibilityService;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Services\BusinessKnowledgeGateService;
use App\Domain\Products\Models\Product;

/**
 * Tenant-facing workspace readiness checklist derived from real persisted state.
 *
 * Does not invent subscription checkout or a role matrix.
 */
class TenantOnboardingChecklistService
{
    public function __construct(
        private readonly BusinessKnowledgeGateService $knowledgeGate,
        private readonly BillingPlanService $plans,
        private readonly AiUsageEligibilityService $eligibility,
        private readonly ModuleEntitlementService $entitlements,
    ) {}

    /**
     * @return array{
     *     complete: bool,
     *     completed_count: int,
     *     total_count: int,
     *     items: list<array{
     *         id: string,
     *         title: string,
     *         description: string,
     *         done: bool,
     *         href: string|null,
     *         label: string|null
     *     }>
     * }
     */
    public function forBusiness(Business $business): array
    {
        $productCount = Product::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->count();

        $knowledge = $this->knowledgeGate->evaluate($business);
        $knowledgeApproved = ($knowledge['status'] ?? null) === 'approved';

        $plan = $this->plans->currentActivePlan($business);
        $eligibility = $this->eligibility->evaluate($business);
        // With credit limits on, AI depends on the subscription and credits, not on a unit plan.
        $usesCredits = $this->eligibility->creditMeteringEnforcementEnabled();
        $aiReady = $usesCredits ? $eligibility['eligible'] : $plan !== null;

        $setting = ChatbotSetting::query()
            ->where('business_id', $business->id)
            ->first();
        $chatbotActive = $setting !== null && $setting->status === ChatbotStatus::Active;

        $items = [
            [
                'id' => 'catalog',
                'title' => 'Add at least one active product',
                'description' => 'The chatbot and order proposals need a tenant-scoped catalog.',
                'done' => $productCount > 0,
                'href' => route('products.create'),
                'label' => 'Add product',
            ],
            [
                'id' => 'knowledge',
                'title' => 'Complete and approve business knowledge',
                'description' => 'Delivery, payment, and policy answers stay grounded in owner-approved knowledge.',
                'done' => $knowledgeApproved,
                'href' => route('chatbot.knowledge.edit'),
                'label' => 'Review knowledge',
            ],
            [
                'id' => 'billing_plan',
                'title' => $usesCredits ? 'Have an active subscription with AI credits' : 'Confirm an AI usage plan is assigned',
                'description' => $usesCredits
                    ? ($aiReady ? 'Your subscription is active and has AI credits.' : ($eligibility['reason'] ?? 'AI replies need an active subscription and credits.'))
                    : ($plan !== null
                    ? 'Plan “'.$plan->name.'” is active for this business.'
                    : 'Ask a platform admin to assign a billing plan before enabling AI eligibility enforcement in production.'),
                'done' => $aiReady,
                'href' => route('billing.usage'),
                'label' => 'View usage',
            ],
            [
                'id' => 'chatbot',
                'title' => 'Activate the chatbot when ready',
                'description' => $chatbotActive
                    ? 'Chatbot status is active for this business.'
                    : 'Activation stays blocked until knowledge is approved.',
                'done' => $chatbotActive,
                'href' => route('chatbot.index'),
                'label' => 'Open chatbot',
            ],
        ];

        // AI readiness steps only apply while the Chatbot module is enabled.
        $chatbotModuleEnabled = $this->entitlements->isEnabled($business, BusinessModule::Chatbot);
        if (! $chatbotModuleEnabled) {
            $items = array_values(array_filter($items, fn (array $item): bool => $item['id'] === 'catalog'));
        }

        $completed = count(array_filter($items, fn (array $item): bool => $item['done']));

        return [
            'complete' => $completed === count($items),
            'completed_count' => $completed,
            'total_count' => count($items),
            'eligibility' => $chatbotModuleEnabled ? $eligibility : null,
            'items' => $items,
        ];
    }
}
