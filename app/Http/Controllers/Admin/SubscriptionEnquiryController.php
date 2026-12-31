<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Enums\SubscriptionEnquiryStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\SubscriptionEnquiry;
use App\Domain\Billing\Services\SubscriptionEnquiryService;
use App\Domain\Businesses\Models\Business;
use App\Http\Controllers\Concerns\DownloadsTransferSlips;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Platform-admin review of subscription enquiries and manual bank-transfer activation.
 * Route group enforces auth + platform.admin; the domain service re-checks.
 */
class SubscriptionEnquiryController extends Controller
{
    use DownloadsTransferSlips;

    public function __construct(
        private readonly SubscriptionEnquiryService $enquiries,
    ) {}

    public function index(Request $request): View
    {
        $status = SubscriptionEnquiryStatus::tryFrom((string) $request->query('status', ''));
        $search = $request->query('q');

        return view('admin.billing.enquiries.index', [
            'enquiries' => $this->enquiries->paginateForAdmin($status, is_string($search) ? $search : null),
            'statuses' => SubscriptionEnquiryStatus::cases(),
            'selectedStatus' => $status,
            'search' => is_string($search) ? $search : '',
        ]);
    }

    public function show(SubscriptionEnquiry $enquiry): View
    {
        $enquiry->load([
            'events' => fn ($q) => $q->orderByDesc('id'),
            'events.actor:id,name',
            'business:id,name,is_active',
            'submittedBusiness:id,name',
            'submittedBy:id,name',
            'assignedAdmin:id,name',
            'paymentVerifiedBy:id,name',
            'activatedBy:id,name',
        ]);

        $linkedBusiness = $enquiry->business ?? $enquiry->submittedBusiness;
        $linkReview = $linkedBusiness !== null
            ? $this->enquiries->linkReview($enquiry, Business::query()->findOrFail($linkedBusiness->id))
            : null;

        return view('admin.billing.enquiries.show', [
            'enquiry' => $enquiry,
            'linkReview' => $linkReview,
            'canReverifyLegacy' => $enquiry->status === SubscriptionEnquiryStatus::PaymentVerified && $enquiry->verified_amount === null,
            'manualTargets' => $enquiry->status->manualTransitions(),
            'businesses' => Business::query()
                ->orderBy('name')
                ->limit(500)
                ->get(['id', 'name', 'is_active']),
        ]);
    }

    public function updateStatus(Request $request, SubscriptionEnquiry $enquiry): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', 'string', Rule::enum(SubscriptionEnquiryStatus::class)],
            'note' => ['nullable', 'string', 'max:2000'],
            'customer_message' => ['nullable', 'string', 'max:500'],
        ]);

        return $this->attempt($enquiry, fn (User $admin) => $this->enquiries->transition(
            $enquiry,
            SubscriptionEnquiryStatus::from($validated['status']),
            $admin,
            $validated['note'] ?? null,
            $validated['customer_message'] ?? null,
        ), 'Enquiry status updated.');
    }

    public function slip(SubscriptionEnquiry $enquiry): StreamedResponse
    {
        return $this->downloadSlip($enquiry);
    }

    public function addNote(Request $request, SubscriptionEnquiry $enquiry): RedirectResponse
    {
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
        ]);

        return $this->attempt($enquiry, fn (User $admin) => $this->enquiries->addNote($enquiry, $admin, $validated['note']), 'Note added.');
    }

    public function assign(SubscriptionEnquiry $enquiry): RedirectResponse
    {
        return $this->attempt($enquiry, fn (User $admin) => $this->enquiries->assignToSelf($enquiry, $admin), 'Enquiry assigned to you.');
    }

    public function linkBusiness(Request $request, SubscriptionEnquiry $enquiry): RedirectResponse
    {
        $validated = $request->validate([
            'business_id' => ['required', 'integer', Rule::exists('businesses', 'id')],
            'confirm_mismatch' => ['nullable', 'boolean'],
        ]);

        $business = Business::query()->findOrFail((int) $validated['business_id']);

        return $this->attempt($enquiry, fn (User $admin) => $this->enquiries->linkBusiness(
            $enquiry,
            $business,
            $admin,
            (bool) ($validated['confirm_mismatch'] ?? false),
        ), 'Business linked.');
    }

    public function verifyPayment(Request $request, SubscriptionEnquiry $enquiry): RedirectResponse
    {
        $validated = $request->validate([
            'bank_reference' => ['required', 'string', 'max:120'],
            'received_amount' => ['required', 'string', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'received_currency' => ['required', 'string', 'size:3', 'alpha'],
            'note' => ['nullable', 'string', 'max:2000'],
            'confirm_funds_received' => ['accepted'],
        ], [
            'confirm_funds_received.accepted' => 'Confirm that the funds were received in the business bank account.',
            'received_amount.regex' => 'Enter the exact amount received, for example 2990.00.',
        ]);

        return $this->attempt($enquiry, fn (User $admin) => $this->enquiries->verifyPayment(
            $enquiry,
            $admin,
            $validated['bank_reference'],
            $validated['received_amount'],
            $validated['received_currency'],
            $validated['note'] ?? null,
        ), 'Payment marked as verified. Activate the subscription when ready.');
    }

    public function activate(Request $request, SubscriptionEnquiry $enquiry): RedirectResponse
    {
        $request->validate([
            'confirm_activation' => ['accepted'],
        ], [
            'confirm_activation.accepted' => 'Confirm activation of the paid subscription period.',
        ]);

        return $this->attempt($enquiry, fn (User $admin) => $this->enquiries->activate($enquiry, $admin), 'Subscription activated for the linked business.');
    }

    /**
     * @param  callable(User): mixed  $action
     */
    private function attempt(SubscriptionEnquiry $enquiry, callable $action, string $success): RedirectResponse
    {
        /** @var User $admin */
        $admin = request()->user();

        try {
            $action($admin);
        } catch (BillingException|InvalidArgumentException $e) {
            return redirect()
                ->route('admin.billing.enquiries.show', $enquiry)
                ->withInput()
                ->withErrors(['enquiry' => $e->getMessage()]);
        }

        return redirect()
            ->route('admin.billing.enquiries.show', $enquiry)
            ->with('success', $success);
    }
}
