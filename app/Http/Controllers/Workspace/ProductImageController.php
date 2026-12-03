<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Media\Exceptions\MediaException;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Products\Services\ProductImageService;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

/**
 * Thin HTTP layer for tenant product/variant images. Storage rules live in
 * {@see ProductImageService}. Filesystem paths are never rendered or logged here.
 */
class ProductImageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly ProductImageService $images,
    ) {}

    public function show(Product $product): Response
    {
        $this->authorize('view', $product);

        return $this->streamImage($product->image_path, $product->image_mime);
    }

    public function showVariant(Product $product, ProductVariant $variant): Response
    {
        $this->authorize('view', $product);
        $this->assertVariantBelongsToProduct($product, $variant);

        return $this->streamImage($variant->image_path, $variant->image_mime);
    }

    public function store(Request $request, Product $product): RedirectResponse
    {
        $this->authorize('update', $product);

        $file = $this->validatedImageFile($request);
        $business = $this->businessContext->business();

        try {
            $this->images->storeForProduct($business, $product, $file);
        } catch (MediaException $exception) {
            return $this->failure($product, 'image', $exception);
        } catch (InvalidArgumentException) {
            abort(403);
        }

        return $this->success($product, 'Product image saved.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        $this->authorize('update', $product);

        $business = $this->businessContext->business();

        try {
            $this->images->clearProductImage($business, $product);
        } catch (InvalidArgumentException) {
            abort(403);
        }

        return $this->success($product, 'Product image removed.');
    }

    public function storeVariant(Request $request, Product $product, ProductVariant $variant): RedirectResponse
    {
        $this->authorize('update', $product);
        $this->assertVariantBelongsToProduct($product, $variant);

        $file = $this->validatedImageFile($request);
        $business = $this->businessContext->business();

        try {
            $this->images->storeForVariant($business, $variant, $file);
        } catch (MediaException $exception) {
            return $this->failure($product, 'variant_image_'.$variant->id, $exception);
        } catch (InvalidArgumentException) {
            abort(403);
        }

        return $this->success($product, 'Variant image saved.');
    }

    public function destroyVariant(Product $product, ProductVariant $variant): RedirectResponse
    {
        $this->authorize('update', $product);
        $this->assertVariantBelongsToProduct($product, $variant);

        $business = $this->businessContext->business();

        try {
            $this->images->clearVariantImage($business, $variant);
        } catch (InvalidArgumentException) {
            abort(403);
        }

        return $this->success($product, 'Variant image removed.');
    }

    private function streamImage(?string $path, ?string $mime): Response
    {
        abort_if(! is_string($path) || $path === '', 404);

        $business = $this->businessContext->business();

        try {
            $bytes = $this->images->readBytesForBusiness($business, $path);
        } catch (MediaException) {
            abort(404);
        }

        $allowed = (array) config('sellora.media.product_image_mimes', []);
        $contentType = in_array($mime, $allowed, true) ? $mime : 'application/octet-stream';

        return response($bytes, 200, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) strlen($bytes),
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    private function assertVariantBelongsToProduct(Product $product, ProductVariant $variant): void
    {
        abort_unless((int) $variant->product_id === (int) $product->id, 404);
    }

    private function validatedImageFile(Request $request): UploadedFile
    {
        $request->validate([
            'image' => ['required', 'file'],
        ], [
            'image.required' => 'Choose an image to upload.',
            'image.file' => 'The upload failed. Try a smaller image.',
            'image.uploaded' => 'The upload failed. Try a smaller image.',
        ]);

        return $request->file('image');
    }

    private function failure(Product $product, string $errorKey, MediaException $exception): RedirectResponse
    {
        $maxMb = round(((int) config('sellora.media.product_image_max_bytes', 5_242_880)) / 1_048_576, 1);

        $message = match ($exception->reasonCode) {
            'unsupported_mime' => 'Use a JPG, PNG or WebP image.',
            'oversized' => 'Image is too large. Maximum size is '.$maxMb.' MB.',
            'malformed' => 'The file is not a valid image.',
            default => 'The image could not be saved. Try again.',
        };

        return redirect()
            ->route('products.edit', $product)
            ->withErrors([$errorKey => $message]);
    }

    private function success(Product $product, string $message): RedirectResponse
    {
        return redirect()
            ->route('products.edit', $product)
            ->with('success', $message);
    }
}
