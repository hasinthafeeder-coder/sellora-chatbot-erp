<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Billing\Models\SubscriptionEnquiry;
use App\Domain\Billing\Services\SubscriptionEnquiryService;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a bank slip from the private disk. Callers must authorize access first.
 */
trait DownloadsTransferSlips
{
    private function downloadSlip(SubscriptionEnquiry $enquiry): StreamedResponse
    {
        $disk = Storage::disk(SubscriptionEnquiryService::SLIP_DISK);
        $path = $enquiry->evidence_path;
        abort_if($path === null || ! $disk->exists($path), 404);

        return $disk->download(
            $path,
            $enquiry->reference.'-slip.'.(pathinfo($path, PATHINFO_EXTENSION) ?: 'bin'),
            ['X-Content-Type-Options' => 'nosniff'],
        );
    }
}
