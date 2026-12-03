<?php

namespace Tests\Feature\Catalog;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Products\Services\ProductImageService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ProductImageTest extends TestCase
{
    use RefreshDatabase;

    private const DISK = ProductImageService::DISK;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(self::DISK);
    }

    public function test_member_can_upload_replace_and_delete_product_image(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-image');
        $product = $this->createProduct($business, 'IMG-1');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('products.image.store', $product), [
                'image' => UploadedFile::fake()->image('first.png', 40, 40),
            ])
            ->assertRedirect(route('products.edit', $product))
            ->assertSessionHas('success', 'Product image saved.');

        $product->refresh();
        $firstPath = $product->image_path;
        $this->assertNotNull($firstPath);
        $this->assertSame('image/png', $product->image_mime);
        $this->assertStringStartsWith($business->id.'/products/'.$product->id.'/', $firstPath);
        Storage::disk(self::DISK)->assertExists($firstPath);

        $this->get(route('products.image', $product))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->post(route('products.image.store', $product), [
            'image' => UploadedFile::fake()->image('second.jpg', 40, 40),
        ])->assertRedirect(route('products.edit', $product));

        $product->refresh();
        $secondPath = $product->image_path;
        $this->assertNotSame($firstPath, $secondPath);
        $this->assertSame('image/jpeg', $product->image_mime);
        Storage::disk(self::DISK)->assertMissing($firstPath);
        Storage::disk(self::DISK)->assertExists($secondPath);

        $this->delete(route('products.image.destroy', $product))
            ->assertRedirect(route('products.edit', $product))
            ->assertSessionHas('success', 'Product image removed.');

        $product->refresh();
        $this->assertNull($product->image_path);
        $this->assertNull($product->image_mime);
        Storage::disk(self::DISK)->assertMissing($secondPath);

        $this->get(route('products.image', $product))->assertNotFound();
    }

    public function test_edit_page_shows_empty_state_preview_and_never_leaks_storage_path(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-image-ui');
        $product = $this->createProduct($business, 'IMG-UI-1');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('products.edit', $product))
            ->assertOk()
            ->assertSee('No image yet', false)
            ->assertSee('enctype="multipart/form-data"', false)
            ->assertSee('action="'.route('products.image.store', $product).'"', false)
            ->assertDontSee('Remove image', false);

        $this->post(route('products.image.store', $product), [
            'image' => UploadedFile::fake()->image('ui.png', 40, 40),
        ]);
        $path = $product->fresh()->image_path;

        $this->get(route('products.edit', $product))
            ->assertOk()
            ->assertDontSee('No image yet', false)
            ->assertSee(route('products.image', $product), false)
            ->assertSee('Remove image', false)
            ->assertDontSee($path, false);

        $this->get(route('products.index'))
            ->assertOk()
            ->assertSee(route('products.image', $product), false)
            ->assertDontSee($path, false);

        $this->assertArrayNotHasKey('image_path', $product->fresh()->toArray());
    }

    public function test_cross_tenant_member_cannot_view_upload_or_delete_product_image(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-image-x');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-image-x');
        $foreign = $this->createProduct($businessB, 'FOREIGN-IMG-1');

        $this->actingAs($userA)->withSession($this->businessSession($businessA));

        $this->post(route('products.image.store', $foreign), [
            'image' => UploadedFile::fake()->image('evil.png', 40, 40),
        ])->assertForbidden();

        $this->delete(route('products.image.destroy', $foreign))->assertForbidden();
        $this->get(route('products.image', $foreign))->assertForbidden();

        $this->assertNull($foreign->fresh()->image_path);
        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    public function test_cross_tenant_member_cannot_read_image_of_other_business(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-image-r');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-image-r');
        $foreign = $this->createProduct($businessB, 'FOREIGN-IMG-2');

        $this->actingAs($userB)
            ->withSession($this->businessSession($businessB))
            ->post(route('products.image.store', $foreign), [
                'image' => UploadedFile::fake()->image('b.png', 40, 40),
            ])
            ->assertRedirect();

        $this->assertNotNull($foreign->fresh()->image_path);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('products.image', $foreign))
            ->assertForbidden();
    }

    public function test_guest_cannot_access_image_routes(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a-image-guest');
        $product = $this->createProduct($business, 'IMG-GUEST');

        $this->get(route('products.image', $product))->assertRedirect();
        $this->post(route('products.image.store', $product), [
            'image' => UploadedFile::fake()->image('g.png', 40, 40),
        ])->assertRedirect();
        $this->assertNull($product->fresh()->image_path);
    }

    public function test_invalid_file_type_is_rejected(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-image-type');
        $product = $this->createProduct($business, 'IMG-TYPE');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('products.edit', $product))
            ->post(route('products.image.store', $product), [
                'image' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
            ])
            ->assertRedirect(route('products.edit', $product))
            ->assertSessionHasErrors(['image' => 'Use a JPG, PNG or WebP image.']);

        $this->post(route('products.image.store', $product), [
            'image' => UploadedFile::fake()->create('evil.php', 10, 'application/x-php'),
        ])->assertSessionHasErrors('image');

        $this->assertNull($product->fresh()->image_path);
        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    public function test_missing_file_is_rejected(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-image-missing');
        $product = $this->createProduct($business, 'IMG-MISSING');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('products.image.store', $product), [])
            ->assertSessionHasErrors('image');
    }

    public function test_oversized_file_is_rejected(): void
    {
        config(['sellora.media.product_image_max_bytes' => 1024]);

        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-image-size');
        $product = $this->createProduct($business, 'IMG-SIZE');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('products.image.store', $product), [
                'image' => UploadedFile::fake()->image('big.png', 600, 600)->size(200),
            ])
            ->assertSessionHasErrors('image');

        $this->assertStringContainsString(
            'too large',
            (string) session('errors')->first('image'),
        );
        $this->assertNull($product->fresh()->image_path);
        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    public function test_corrupt_image_content_is_rejected(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-image-corrupt');
        $product = $this->createProduct($business, 'IMG-CORRUPT');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('products.image.store', $product), [
                'image' => UploadedFile::fake()->createWithContent('fake.png', 'not really an image'),
            ])
            ->assertSessionHasErrors('image');

        $this->assertNull($product->fresh()->image_path);
    }

    public function test_variant_image_upload_replace_delete_and_ownership(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-image-variant');
        $product = $this->createProduct($business, 'IMG-VAR-1');
        $variant = $this->createVariant($product, 'IMG-VAR-1-V1');
        $otherProduct = $this->createProduct($business, 'IMG-VAR-2');
        $otherVariant = $this->createVariant($otherProduct, 'IMG-VAR-2-V1');

        $this->actingAs($user)->withSession($this->businessSession($business));

        $this->post(route('products.variants.image.store', [$product, $variant]), [
            'image' => UploadedFile::fake()->image('v1.png', 40, 40),
        ])
            ->assertRedirect(route('products.edit', $product))
            ->assertSessionHas('success', 'Variant image saved.');

        $variant->refresh();
        $firstPath = $variant->image_path;
        $this->assertNotNull($firstPath);
        Storage::disk(self::DISK)->assertExists($firstPath);

        $this->get(route('products.variants.image', [$product, $variant]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png');

        $this->post(route('products.variants.image.store', [$product, $variant]), [
            'image' => UploadedFile::fake()->image('v2.png', 40, 40),
        ])->assertRedirect(route('products.edit', $product));

        $secondPath = $variant->fresh()->image_path;
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk(self::DISK)->assertMissing($firstPath);

        // Variant of a different product cannot be addressed through this product.
        $this->post(route('products.variants.image.store', [$product, $otherVariant]), [
            'image' => UploadedFile::fake()->image('x.png', 40, 40),
        ])->assertNotFound();
        $this->get(route('products.variants.image', [$product, $otherVariant]))->assertNotFound();
        $this->delete(route('products.variants.image.destroy', [$product, $otherVariant]))->assertNotFound();
        $this->assertNull($otherVariant->fresh()->image_path);

        $this->delete(route('products.variants.image.destroy', [$product, $variant]))
            ->assertRedirect(route('products.edit', $product))
            ->assertSessionHas('success', 'Variant image removed.');

        $this->assertNull($variant->fresh()->image_path);
        Storage::disk(self::DISK)->assertMissing($secondPath);
    }

    public function test_variant_image_invalid_type_error_is_scoped_to_variant(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-image-variant-type');
        $product = $this->createProduct($business, 'IMG-VAR-T');
        $variant = $this->createVariant($product, 'IMG-VAR-T-V1');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('products.variants.image.store', [$product, $variant]), [
                'image' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
            ])
            ->assertSessionHasErrors(['variant_image_'.$variant->id]);

        $this->assertNull($variant->fresh()->image_path);
    }

    public function test_cross_tenant_variant_image_access_is_forbidden(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-image-variant-x');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-image-variant-x');
        $foreign = $this->createProduct($businessB, 'FOREIGN-VAR-1');
        $foreignVariant = $this->createVariant($foreign, 'FOREIGN-VAR-1-V1');

        $this->actingAs($userA)->withSession($this->businessSession($businessA));

        $this->post(route('products.variants.image.store', [$foreign, $foreignVariant]), [
            'image' => UploadedFile::fake()->image('evil.png', 40, 40),
        ])->assertForbidden();
        $this->delete(route('products.variants.image.destroy', [$foreign, $foreignVariant]))->assertForbidden();
        $this->get(route('products.variants.image', [$foreign, $foreignVariant]))->assertForbidden();

        $this->assertNull($foreignVariant->fresh()->image_path);
        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        return [$user, $business];
    }

    private function createProduct(Business $business, string $sku): Product
    {
        return Product::query()->create([
            'business_id' => $business->id,
            'sku' => $sku,
            'name' => 'Image product '.$sku,
            'description' => 'Product description',
            'is_active' => true,
        ]);
    }

    private function createVariant(Product $product, string $sku): ProductVariant
    {
        return ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => $sku,
            'name' => 'Standard',
            'price' => '100.00',
            'cost_price' => '50.00',
            'is_available' => true,
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}
