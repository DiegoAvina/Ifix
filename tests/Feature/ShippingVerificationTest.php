<?php

namespace Tests\Feature;

use App\Filament\Pages\EnviaSettingsPage;
use App\Filament\Resources\ShippingBoxResource;
use App\Filament\Support\StaffAccess;
use App\Models\Shipping\EnviaPreparation;
use App\Models\Shipping\EnviaSetting;
use App\Models\Shipping\ShippingBox;
use App\Models\Shipping\VariantShippingVerification;
use App\Models\User;
use App\Services\Shipping\Envia\OrderPackageWeight;
use App\Services\Shipping\Envia\ShipmentPreparer;
use App\Services\Shipping\Envia\ShippingFixLinks;
use App\Services\Shipping\ProductWeightCatalog;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoProductsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Lunar\Admin\Filament\Resources\OrderResource\Pages\ManageOrder;
use Lunar\Admin\Filament\Resources\ProductResource;
use Lunar\Admin\Filament\Resources\ProductResource\Pages\ManageProductShipping;
use Lunar\Admin\Filament\Resources\ProductVariantResource\Pages\ManageVariantShipping;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Country;
use Lunar\Models\Order;
use Lunar\Models\OrderAddress;
use Lunar\Models\OrderLine;
use Lunar\Models\ProductVariant;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Antes de la etapa 6: "peso y medidas verificados" desde el panel
 * (Producto → Envío) y botones que llevan a corregir cada aviso de envío.
 */
class ShippingVerificationTest extends TestCase
{
    use RefreshDatabase;

    private ProductVariant $variant;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        config(['envia.token' => 'token-de-prueba', 'envia.base_url' => 'https://api-test.envia.com', 'envia.auto_prepare' => false]);

        $this->seed(DatabaseSeeder::class);
        $this->seed(DemoProductsSeeder::class);

        $this->variant = ProductVariant::query()->firstOrFail();
        $this->variant->update([
            'weight_value' => 400, 'weight_unit' => 'g',
            'length_value' => 8, 'length_unit' => 'cm', 'width_value' => 8, 'width_unit' => 'cm', 'height_value' => 20, 'height_unit' => 'cm',
            'stock' => 10, 'backorder' => 0, 'purchasable' => 'in_stock',
        ]);
        // Peso del catálogo de estimaciones: hoy cuenta como "estimado".
        config(['product_weights' => [$this->variant->sku => ['grams' => 400, 'status' => 'estimado']]]);

        EnviaSetting::query()->create(['carriers' => ['dhl'], 'handling_cost' => 0, 'sender_postcode' => '44100']);
    }

    // ── Fixtures ────────────────────────────────────────────────────────

    private function staff(bool $admin = true, array $permissions = []): Staff
    {
        $staff = Staff::query()->create([
            'first_name' => 'Diego', 'last_name' => 'IFIX', 'email' => 'staff'.uniqid().'@example.com',
            'password' => 'password', 'admin' => $admin,
        ]);

        foreach ($permissions as $permission) {
            $staff->givePermissionTo(Permission::findOrCreate($permission, 'staff'));
        }

        return $staff;
    }

    private function order(?ProductVariant $variant = null): Order
    {
        $order = Order::factory()->create([
            'user_id' => User::factory()->create()->id,
            'status' => 'payment-received',
            'placed_at' => now(),
            'currency_code' => 'MXN',
            'compare_currency_code' => 'MXN',
            'sub_total' => 30000, 'shipping_total' => 14900, 'tax_total' => 0, 'total' => 44900,
        ]);

        OrderLine::factory()->create([
            'order_id' => $order->id,
            'purchasable_type' => ProductVariant::morphName(),
            'purchasable_id' => ($variant ?? $this->variant)->id,
            'type' => 'physical',
            'description' => 'Cera líquida',
            'quantity' => 1,
        ]);

        OrderAddress::factory()->create([
            'order_id' => $order->id, 'type' => 'shipping', 'postcode' => '44720', 'city' => 'Guadalajara',
            'country_id' => (Country::query()->first() ?? Country::factory()->create())->id,
        ]);

        return $order->fresh();
    }

    private function box(): ShippingBox
    {
        return ShippingBox::query()->create([
            'name' => 'Mediana', 'length_cm' => 30, 'width_cm' => 20, 'height_cm' => 15,
            'weight_kg' => 0.2, 'max_weight_kg' => 5, 'active' => true,
        ]);
    }

    private function onlyVariantProduct()
    {
        $product = $this->variant->product;
        $product->variants()->whereKeyNot($this->variant->id)->get()->each->forceDelete();

        return $product->fresh();
    }

    // ── Verificación ────────────────────────────────────────────────────

    public function test_a_verified_variant_is_no_longer_estimated(): void
    {
        $catalog = app(ProductWeightCatalog::class);
        $this->assertSame('estimado', $catalog->unverified($this->variant));

        VariantShippingVerification::verify($this->variant, $this->staff());

        $this->assertNull($catalog->unverified($this->variant->fresh()));
        $this->assertSame([], app(OrderPackageWeight::class)->forOrder($this->order())['estimated']);
    }

    public function test_changing_weight_or_measures_voids_the_verification(): void
    {
        VariantShippingVerification::verify($this->variant, $this->staff());
        $catalog = app(ProductWeightCatalog::class);

        // Mismo peso estimado, otras medidas: vuelve a contar como estimado.
        $this->variant->update(['height_value' => 25]);
        $this->assertNull(VariantShippingVerification::currentFor($this->variant->fresh()));
        $this->assertSame('estimado', $catalog->unverified($this->variant->fresh()));

        // Volver a los datos verificados la reactiva (son los mismos datos).
        $this->variant->update(['height_value' => 20]);
        $this->assertNotNull(VariantShippingVerification::currentFor($this->variant->fresh()));

        // Cambiar la unidad también la anula.
        $this->variant->update(['weight_value' => 0.4, 'weight_unit' => 'kg']);
        $this->assertNull(VariantShippingVerification::currentFor($this->variant->fresh()));
    }

    public function test_a_verified_order_is_prepared_instead_of_waiting_for_verification(): void
    {
        $this->box();
        $order = $this->order();

        $this->assertSame(EnviaPreparation::NEEDS_VERIFICATION, app(ShipmentPreparer::class)->prepare($order)->status);

        VariantShippingVerification::verify($this->variant, $this->staff());
        Http::fake([
            'geocodes.envia.com/*' => Http::response([['locality' => 'Guadalajara', 'state' => ['name' => 'Jalisco', 'code' => ['2digit' => 'JA']], 'suburbs' => ['Centro']]]),
            'api-test.envia.com/ship/rate/' => Http::response(['meta' => 'rate', 'data' => [[
                'carrier' => 'dhl', 'carrierDescription' => 'DHL', 'service' => 'express', 'serviceDescription' => 'Express',
                'dropOffDescription' => 'Puerta a puerta', 'deliveryEstimate' => '1 día', 'totalPrice' => 150, 'currency' => 'MXN',
            ]]]),
        ]);

        $preparation = app(ShipmentPreparer::class)->prepare($order, force: true);

        $this->assertSame(EnviaPreparation::READY, $preparation->status);
    }

    public function test_the_shipping_page_marks_and_unmarks_the_verification(): void
    {
        $staff = $this->staff();
        $this->actingAs($staff, 'staff');
        $product = $this->onlyVariantProduct();

        Livewire::test(ManageProductShipping::class, ['record' => $product->getRouteKey()])
            ->assertSee('ESTIMADOS (no verificados)')
            ->assertActionVisible('verify_shipping')
            ->assertActionHidden('unverify_shipping')
            ->callAction('verify_shipping')
            ->assertNotified('Peso y medidas marcados como verificados');

        $verification = VariantShippingVerification::query()->sole();
        $this->assertSame($this->variant->id, $verification->product_variant_id);
        $this->assertSame('Diego IFIX', $verification->staff_name);
        $this->assertSame($staff->id, $verification->staff_id);

        Livewire::test(ManageProductShipping::class, ['record' => $product->getRouteKey()])
            ->assertSee('Peso y medidas verificados por Diego IFIX')
            ->assertActionHidden('verify_shipping')
            ->callAction('unverify_shipping');

        $this->assertSame(0, VariantShippingVerification::query()->count());
    }

    public function test_the_variant_shipping_page_also_has_the_button(): void
    {
        $this->actingAs($this->staff(), 'staff');

        Livewire::test(ManageVariantShipping::class, ['record' => $this->variant->getRouteKey()])
            ->assertActionVisible('verify_shipping')
            ->callAction('verify_shipping');

        $this->assertNotNull(VariantShippingVerification::currentFor($this->variant->fresh()));
    }

    public function test_it_cannot_be_verified_without_a_valid_weight(): void
    {
        $this->actingAs($this->staff(), 'staff');
        $this->variant->update(['weight_value' => 0]);

        Livewire::test(ManageVariantShipping::class, ['record' => $this->variant->getRouteKey()])
            ->assertActionDisabled('verify_shipping');

        $this->assertSame(0, VariantShippingVerification::query()->count());
    }

    public function test_only_staff_who_manage_products_see_the_button(): void
    {
        $this->actingAs($this->staff(admin: false, permissions: ['sales:manage-orders']), 'staff');

        $this->assertFalse(app(StaffAccess::class)::any('catalog:manage-products'));
        $this->assertSame([], array_filter(app(ShippingFixLinks::class)->forOrder($this->order()), fn ($l) => str_contains($l['label'], 'peso')));
    }

    // ── Botones para corregir ───────────────────────────────────────────

    public function test_each_problem_links_to_the_page_where_it_is_fixed(): void
    {
        $this->actingAs($this->staff(), 'staff');
        $product = $this->onlyVariantProduct();
        EnviaSetting::current()->update(['sender_postcode' => null]);

        $links = collect(app(ShippingFixLinks::class)->forOrder($this->order()));

        $this->assertSame(ProductResource::getUrl('shipping', ['record' => $product]), $links->firstWhere('label', 'Verificar peso y medidas: Cera líquida')['url']);
        // Sin cajas reales.
        $this->assertSame(ShippingBoxResource::getUrl('index'), $links->firstWhere('label', 'Revisar cajas de envío')['url']);
        // Remitente incompleto.
        $this->assertSame(EnviaSettingsPage::getUrl(), $links->firstWhere('label', 'Abrir configuración de Envia')['url']);
    }

    public function test_missing_weight_links_to_capture_it_and_fixed_problems_have_no_button(): void
    {
        $this->actingAs($this->staff(), 'staff');
        $this->box();
        EnviaSetting::current()->update(['sender_name' => 'IFIX', 'sender_phone' => '3300000000', 'sender_email' => 'a@b.mx', 'sender_street' => 'Calle', 'sender_number' => '1', 'sender_district' => 'Centro', 'sender_city' => 'Guadalajara', 'sender_state' => 'JA']);

        $this->variant->update(['weight_value' => 0]);
        $this->assertSame(['Capturar peso: Cera líquida'], array_column(app(ShippingFixLinks::class)->forOrder($this->order()), 'label'));

        $this->variant->update(['weight_value' => 450]);
        $this->assertSame([], app(ShippingFixLinks::class)->forOrder($this->order()));
    }

    public function test_the_order_page_shows_the_buttons_next_to_the_warnings(): void
    {
        $this->actingAs($this->staff(), 'staff');
        $order = $this->order();
        app(ShipmentPreparer::class)->prepare($order);

        Livewire::test(ManageOrder::class, ['record' => $order->getRouteKey()])
            ->assertSee('Verificar peso y medidas: Cera líquida')
            ->mountAction('envia_quote')
            ->assertSee('Pésalos y márcalos como verificados en Producto → Envío')
            ->assertSee('Verificar peso y medidas: Cera líquida');
    }
}
