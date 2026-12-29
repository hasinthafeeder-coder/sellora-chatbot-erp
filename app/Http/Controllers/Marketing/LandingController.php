<?php

namespace App\Http\Controllers\Marketing;

use App\Domain\Billing\Services\StripeCatalogService;
use App\Domain\Billing\Services\SubscriptionPlanCatalog;
use App\Domain\Marketing\Services\MarketingFeatureCatalog;
use App\Http\Controllers\Controller;
use App\Support\Brand;
use Illuminate\Http\Request;
use Illuminate\View\View;

class LandingController extends Controller
{
    public function __construct(
        private readonly MarketingFeatureCatalog $features,
        private readonly StripeCatalogService $stripeCatalog,
        private readonly SubscriptionPlanCatalog $plans,
    ) {}

    public function __invoke(Request $request): View
    {
        return view('marketing.landing', [
            'brandName' => Brand::productName(),
            'attribution' => Brand::attribution(),
            'tagline' => Brand::tagline(),
            'description' => Brand::description(),
            'announcement' => Brand::announcement(),
            'features' => $this->features->features(),
            'integrations' => $this->features->integrations(),
            'faqs' => $this->features->faqs(),
            'subscription' => $this->stripeCatalog->subscriptionPlan(),
            'creditPacks' => $this->stripeCatalog->enabledCreditPacks(),
            'creditTopUpAvailable' => $this->stripeCatalog->creditTopUpAvailable(),
            'subscriptionCheckoutAvailable' => $this->plans->gatewayCheckoutAvailable(),
            'subscriptionEnquiryMode' => $this->plans->enquiryModeEnabled(),
            'paymentMode' => $this->features->paymentMode(),
            'contactEmail' => Brand::contactEmail(),
            'year' => (int) now('Asia/Colombo')->year,
        ]);
    }
}
