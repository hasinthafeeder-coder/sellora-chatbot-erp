<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Payments\Exceptions\PaymentException;
use App\Domain\Payments\Models\OrderPayment;
use App\Domain\Payments\Services\OrderPaymentService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Payments\CollectCodPaymentRequest;
use App\Http\Requests\Payments\DecidePaymentRequest;
use App\Http\Requests\Payments\SubmitBankEvidenceRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Thin HTTP layer for Task 32 Phase C payments. Domain rules live in
 * {@see OrderPaymentService}. There is no route that lets a customer or
 * chatbot mark an order paid.
 */
class OrderPaymentController extends Controller
{
    use AuthorizesRequests;

    public const EVIDENCE_DISK = 'payment_evidence';

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly OrderService $orders,
        private readonly OrderPaymentService $payments,
    ) {}

    public function codCollect(CollectCodPaymentRequest $request, Order $order): RedirectResponse
    {
        $business = $this->businessContext->business();
        $this->orders->assertBelongsToBusiness($business, $order);

        $data = $request->validated();

        try {
            $payment = $this->payments->recordCodCollection($business, $order, $request->user(), [
                'amount' => $data['amount'],
                'reference' => $data['reference'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);
        } catch (PaymentException $exception) {
            return redirect()
                ->route('orders.show', $order)
                ->withInput()
                ->withErrors(['payment' => $exception->getMessage()]);
        }

        return redirect()
            ->route('orders.show', $order)
            ->with('success', 'COD collection of '.$payment->amount.' '.$payment->currency.' recorded.');
    }

    public function bankEvidence(SubmitBankEvidenceRequest $request, Order $order): RedirectResponse
    {
        $business = $this->businessContext->business();
        $this->orders->assertBelongsToBusiness($business, $order);

        $data = $request->validated();

        /** @var UploadedFile $file */
        $file = $request->file('evidence');
        $extension = strtolower($file->guessExtension() ?: 'bin');
        $path = $business->id.'/'.$order->id.'/'.Str::uuid()->toString().'.'.$extension;

        Storage::disk(self::EVIDENCE_DISK)->putFileAs(
            $business->id.'/'.$order->id,
            $file,
            basename($path),
        );

        try {
            $payment = $this->payments->submitBankTransferEvidence($business, $order, $request->user(), [
                'evidence_path' => $path,
                'evidence_original_name' => $this->safeOriginalName($file),
                'amount' => $data['amount'] ?? null,
                'reference' => $data['reference'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);
        } catch (PaymentException $exception) {
            Storage::disk(self::EVIDENCE_DISK)->delete($path);

            return redirect()
                ->route('orders.show', $order)
                ->withInput()
                ->withErrors(['payment' => $exception->getMessage()]);
        } catch (\Throwable $exception) {
            Storage::disk(self::EVIDENCE_DISK)->delete($path);

            throw $exception;
        }

        // Idempotent replay returned an existing record: drop the duplicate upload.
        if ($payment->evidence_path !== $path) {
            Storage::disk(self::EVIDENCE_DISK)->delete($path);
        }

        return redirect()
            ->route('orders.show', $order)
            ->with('success', 'Bank-transfer evidence submitted. Payment is under review, not paid.');
    }

    public function decide(DecidePaymentRequest $request, OrderPayment $payment): RedirectResponse
    {
        $business = $this->businessContext->business();
        $order = $payment->order;

        $data = $request->validated();

        try {
            $decided = $this->payments->decideBankTransfer(
                $business,
                $payment,
                $request->user(),
                $data['decision'],
                $data['notes'] ?? null,
            );
        } catch (PaymentException $exception) {
            return redirect()
                ->route('orders.show', $order)
                ->withInput()
                ->withErrors(['payment' => $exception->getMessage()]);
        }

        return redirect()
            ->route('orders.show', $order)
            ->with('success', 'Payment marked '.$decided->status->label().'.');
    }

    public function evidence(OrderPayment $payment): StreamedResponse
    {
        $order = $payment->order;
        abort_if($order === null, 404);

        $this->authorize('reviewPayment', $order);

        $business = $this->businessContext->business();
        abort_unless((int) $payment->business_id === (int) $business->id, 404);

        $path = $payment->evidence_path;
        abort_if($path === null || ! Storage::disk(self::EVIDENCE_DISK)->exists($path), 404);

        $extension = pathinfo($path, PATHINFO_EXTENSION) ?: 'bin';

        return Storage::disk(self::EVIDENCE_DISK)->download(
            $path,
            'payment-'.$payment->id.'-evidence.'.$extension,
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }

    private function safeOriginalName(UploadedFile $file): ?string
    {
        $name = basename((string) $file->getClientOriginalName());
        $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
        $name = trim($name);

        return $name === '' ? null : Str::limit($name, 200, '');
    }
}
