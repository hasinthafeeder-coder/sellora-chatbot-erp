<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Billing\Services\SubscriptionEnquiryService;
use App\Domain\Billing\Services\SubscriptionPlanCatalog;
use App\Domain\Billing\Services\SubscriptionStatusService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Http\Controllers\Concerns\DownloadsTransferSlips;
use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\SubmitTransferSlipRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Subscription payment by bank transfer for the billing owner. Nothing here activates
 * a subscription: a platform admin verifies the money first.
 */
class BankTransferController extends Controller
{
    use DownloadsTransferSlips;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly BillingOwnerService $billingOwners,
        private readonly SubscriptionEnquiryService $enquiries,
        private readonly SubscriptionBillingService $subscriptions,
        private readonly SubscriptionStatusService $subscriptionStatus,
        private readonly SubscriptionPlanCatalog $plans,
    ) {}

    public function show(Request $request): View
    {
        $business = $this->ownedBusiness($request);

        return view('billing.bank-transfer', [
            'plan' => $this->plans->offeredPlans()[0] ?? null,
            'bankDetails' => $this->enquiries->bankDetails(),
            'blocker' => $this->enquiries->bankTransferBlocker($business),
            'openRequest' => $this->enquiries->openPaymentRequest($business),
            'paymentRequests' => $this->enquiries->paymentRequests($business),
            'payments' => $this->subscriptions->paymentHistory($business),
            'subscriptionStatus' => $this->subscriptionStatus->forBusiness($business),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $business = $this->ownedBusiness($request);
        $validated = $request->validate([
            'contact_number' => ['required', 'string', 'max:40', 'regex:/^\+?[0-9 ()\-]{7,40}$/'],
        ], [
            'contact_number.regex' => 'Enter a valid WhatsApp or contact number (digits, spaces, +, brackets or dashes).',
        ]);

        try {
            $this->enquiries->requestBankTransfer($business, $request->user(), $validated['contact_number']);
        } catch (BillingException $e) {
            return redirect()->route('billing.bank-transfer')->withInput()->withErrors(['transfer' => $e->getMessage()]);
        }

        return redirect()->route('billing.bank-transfer')
            ->with('success', 'Payment request ready. Make the transfer, then upload your slip.');
    }

    public function submitSlip(SubmitTransferSlipRequest $request): RedirectResponse
    {
        $business = $this->ownedBusiness($request);

        /** @var UploadedFile $file */
        $file = $request->file('slip');
        $disk = Storage::disk(SubscriptionEnquiryService::SLIP_DISK);
        $path = $disk->putFileAs(
            'subscription-slips/'.$business->id,
            $file,
            Str::uuid()->toString().'.'.strtolower($file->guessExtension() ?: 'bin'),
        );

        if ($path === false) {
            return redirect()->route('billing.bank-transfer')
                ->withErrors(['slip' => 'The slip could not be saved. Please try again.']);
        }

        try {
            $this->enquiries->submitTransferSlip(
                $business,
                $request->user(),
                $path,
                $file->getClientOriginalName(),
                $request->validated('customer_reference'),
            );
        } catch (BillingException $e) {
            $disk->delete($path);

            return redirect()->route('billing.bank-transfer')->withErrors(['transfer' => $e->getMessage()]);
        } catch (Throwable $e) {
            $disk->delete($path);

            throw $e;
        }

        return redirect()->route('billing.bank-transfer')
            ->with('success', 'Slip received. Your subscription starts after we confirm the money in our bank account.');
    }

    public function slip(Request $request, int $enquiry): StreamedResponse
    {
        $owned = $this->enquiries->findOwned($this->ownedBusiness($request), $enquiry);
        abort_if($owned === null, 404);

        return $this->downloadSlip($owned);
    }

    private function ownedBusiness(Request $request): Business
    {
        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);
        $this->billingOwners->assertUserOwnsBusinessBilling($request->user(), $business);

        return $business;
    }
}
