<?php

namespace App\Domain\Products\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Media\Exceptions\MediaException;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Tenant-owned product/variant image storage on a private disk.
 * Delivery is always via authorized controllers — never expose filesystem paths to customers.
 */
class ProductImageService
{
    public const DISK = 'product_images';

    /**
     * @return array{path: string, mime: string}
     */
    public function storeForProduct(Business $business, Product $product, UploadedFile $file): array
    {
        $this->assertProductBelongs($business, $product);
        [$mime, $extension] = $this->validateImageFile($file);

        $path = sprintf(
            '%d/products/%d/%s.%s',
            $business->id,
            $product->id,
            Str::uuid()->toString(),
            $extension,
        );

        Storage::disk(self::DISK)->putFileAs(
            dirname($path),
            $file,
            basename($path),
        );

        $previous = $product->image_path;
        $product->forceFill([
            'image_path' => $path,
            'image_mime' => $mime,
        ])->save();

        if (is_string($previous) && $previous !== '' && $previous !== $path) {
            $this->deletePath($previous);
        }

        return ['path' => $path, 'mime' => $mime];
    }

    /**
     * @return array{path: string, mime: string}
     */
    public function storeForVariant(Business $business, ProductVariant $variant, UploadedFile $file): array
    {
        $variant->loadMissing('product');
        $product = $variant->product;
        if ($product === null) {
            throw new InvalidArgumentException('Variant must belong to a product.');
        }

        $this->assertProductBelongs($business, $product);
        [$mime, $extension] = $this->validateImageFile($file);

        $path = sprintf(
            '%d/products/%d/variants/%d/%s.%s',
            $business->id,
            $product->id,
            $variant->id,
            Str::uuid()->toString(),
            $extension,
        );

        Storage::disk(self::DISK)->putFileAs(
            dirname($path),
            $file,
            basename($path),
        );

        $previous = $variant->image_path;
        $variant->forceFill([
            'image_path' => $path,
            'image_mime' => $mime,
        ])->save();

        if (is_string($previous) && $previous !== '' && $previous !== $path) {
            $this->deletePath($previous);
        }

        return ['path' => $path, 'mime' => $mime];
    }

    public function clearProductImage(Business $business, Product $product): void
    {
        $this->assertProductBelongs($business, $product);
        $path = $product->image_path;
        $product->forceFill([
            'image_path' => null,
            'image_mime' => null,
        ])->save();

        if (is_string($path) && $path !== '') {
            $this->deletePath($path);
        }
    }

    public function clearVariantImage(Business $business, ProductVariant $variant): void
    {
        $variant->loadMissing('product');
        $product = $variant->product;
        if ($product === null) {
            throw new InvalidArgumentException('Variant must belong to a product.');
        }

        $this->assertProductBelongs($business, $product);
        $path = $variant->image_path;
        $variant->forceFill([
            'image_path' => null,
            'image_mime' => null,
        ])->save();

        if (is_string($path) && $path !== '') {
            $this->deletePath($path);
        }
    }

    /**
     * Resolve the best image for a product (variant-specific preferred when present).
     *
     * @return array{path: string, mime: string, owner: string}|null
     */
    public function resolveDisplayImage(Product $product, ?ProductVariant $variant = null): ?array
    {
        if ($variant !== null
            && is_string($variant->image_path)
            && $variant->image_path !== ''
            && Storage::disk(self::DISK)->exists($variant->image_path)) {
            return [
                'path' => $variant->image_path,
                'mime' => (string) ($variant->image_mime ?: 'image/jpeg'),
                'owner' => 'variant',
            ];
        }

        if (is_string($product->image_path)
            && $product->image_path !== ''
            && Storage::disk(self::DISK)->exists($product->image_path)) {
            return [
                'path' => $product->image_path,
                'mime' => (string) ($product->image_mime ?: 'image/jpeg'),
                'owner' => 'product',
            ];
        }

        return null;
    }

    public function readBytesForBusiness(Business $business, string $path): string
    {
        $this->assertPathBelongsToBusiness($business, $path);

        if (! Storage::disk(self::DISK)->exists($path)) {
            throw MediaException::unavailable('Product image is missing.');
        }

        $bytes = Storage::disk(self::DISK)->get($path);
        if (! is_string($bytes) || $bytes === '') {
            throw MediaException::malformed();
        }

        return $bytes;
    }

    public function assertPathBelongsToBusiness(Business $business, string $path): void
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        if ($path === '' || str_contains($path, '..')) {
            throw MediaException::unauthorized();
        }

        $prefix = $business->id.'/';
        if (! str_starts_with($path, $prefix)) {
            throw MediaException::unauthorized();
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function validateImageFile(UploadedFile $file): array
    {
        $maxBytes = (int) config('sellora.media.product_image_max_bytes', 5_242_880);
        if ($file->getSize() === false || $file->getSize() < 1 || $file->getSize() > $maxBytes) {
            throw MediaException::oversized($maxBytes);
        }

        $mime = (string) ($file->getMimeType() ?: '');
        $allowed = (array) config('sellora.media.product_image_mimes', [
            'image/jpeg',
            'image/png',
            'image/webp',
        ]);

        if ($mime === '' || ! in_array($mime, $allowed, true)) {
            throw MediaException::unsupportedMime($mime);
        }

        // Verify content is actually an image (do not trust browser MIME alone).
        $realPath = $file->getRealPath();
        if ($realPath === false || @getimagesize($realPath) === false) {
            throw MediaException::malformed();
        }

        $extension = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => 'bin',
        };

        return [$mime, $extension];
    }

    private function assertProductBelongs(Business $business, Product $product): void
    {
        if ((int) $product->business_id !== (int) $business->id) {
            throw new InvalidArgumentException('Product does not belong to the active business.');
        }
    }

    private function deletePath(string $path): void
    {
        if (Storage::disk(self::DISK)->exists($path)) {
            Storage::disk(self::DISK)->delete($path);
        }
    }
}
