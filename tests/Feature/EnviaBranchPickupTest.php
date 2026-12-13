<?php

namespace Tests\Feature;

use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use App\Services\Shipping\Envia\CarrierSelector;
use App\Services\Shipping\Envia\ServiceModality;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Servicios que exigen llevar el paquete a una sucursal de origen
 * ("Sucursal a puerta"): modalidad por dropOff, preferencia del panel y
 * bloqueo mientras IFIX no tenga sucursal de origen configurada.
 */
class EnviaBranchPickupTest extends TestCase
{
    use RefreshDatabase;

    private function option(string $service, float $price, ?string $dropOff, ?string $description = null): array
    {
        return [
            'carrier' => 'paquetexpress', 'carrierDescription' => 'Paquetexpress',
            'service' => $service, 'serviceDescription' => $description ?? ucfirst($service),
            'dropOff' => $dropOff, 'deliveryEstimate' => '1-2 días', 'deliveryDate' => null,
            'totalPrice' => $price, 'currency' => 'MXN',
        ];
    }

    private function settings(array $attributes = []): EnviaSetting
    {
        return EnviaSetting::query()->create([
            'carriers' => ['paquetexpress'],
            'selection_strategy' => 'cheapest',
            'exclude_branch_delivery' => true,
            'exclude_branch_pickup' => true,
            ...$attributes,
        ]);
    }

    private function select(array $options, EnviaSetting $settings): array
    {
        $quote = new EnviaQuote(['options' => $options]);
        $quote->created_at = now();

        return app(CarrierSelector::class)->select($quote, $settings);
    }

    public static function modalities(): array
    {
        return [
            'puerta a puerta' => ['Puerta a puerta', null, 'door', 'door'],
            'sucursal a puerta' => ['Sucursal a puerta', null, 'branch', 'door'],
            'puerta a sucursal' => ['Puerta a sucursal', null, 'door', 'branch'],
            'sucursal a sucursal' => ['Sucursal a sucursal', null, 'branch', 'branch'],
            'inglés door - branch' => ['Door - Branch', null, 'door', 'branch'],
            'inglés branch to door' => ['Branch to Door', null, 'branch', 'door'],
            'mayúsculas' => ['SUCURSAL A PUERTA', null, 'branch', 'door'],
            'sin dropOff, por nombre ocurre - domicilio' => [null, 'Ocurre - domicilio', 'branch', 'door'],
            'sin dropOff, por nombre domicilio - ocurre' => [null, 'Domicilio - ocurre', 'door', 'branch'],
            'sin descripción reconocible' => [null, 'Terrestre', null, null],
            'texto de una sola parte' => ['Sucursal', 'Económico', null, null],
        ];
    }

    #[DataProvider('modalities')]
    public function test_drop_off_origin_and_destination_are_told_apart(?string $dropOff, ?string $description, ?string $origin, ?string $destination): void
    {
        $option = $this->option('svc', 10, $dropOff, $description);

        $this->assertSame(['origin' => $origin, 'destination' => $destination], ServiceModality::of($option));
        $this->assertSame($origin === 'branch', ServiceModality::picksUpAtBranch($option));
        $this->assertSame($destination === 'branch', ServiceModality::deliversToBranch($option));
    }

    public function test_selection_skips_branch_pickup_and_keeps_the_reason(): void
    {
        $choice = $this->select([
            $this->option('ground_od', 24.36, 'Sucursal a puerta'),
            $this->option('ground_do', 26.68, 'Puerta a sucursal'),
            $this->option('ground', 191.40, 'Puerta a puerta'),
        ], $this->settings());

        $this->assertSame('ground', $choice['option']['service']);
        $why = collect($choice['excluded'])->pluck('why', 'service');
        $this->assertSame('Requiere llevar el paquete a una sucursal y IFIX no tiene sucursal de origen configurada.', $why['Ground_od']);
        $this->assertSame('entrega en sucursal (el cliente tendría que recogerlo)', $why['Ground_do']);
    }

    public function test_turning_the_switch_off_does_not_allow_unconfigured_branch_pickup(): void
    {
        $settings = $this->settings(['exclude_branch_pickup' => false, 'exclude_branch_delivery' => false]);

        $choice = $this->select([
            $this->option('ground_od', 24.36, 'Sucursal a puerta'),
            $this->option('ground_do', 26.68, 'Puerta a sucursal'),
        ], $settings);

        // Sin sucursal de origen configurada sigue bloqueado; la entrega en sucursal sí se permite.
        $this->assertSame('ground_do', $choice['option']['service']);
        $this->assertStringContainsString('no tiene sucursal de origen', collect($choice['excluded'])->firstWhere('service', 'Ground_od')['why']);
    }

    public function test_only_branch_pickup_options_are_left_means_nothing_is_selected(): void
    {
        $choice = $this->select([
            $this->option('ground_od', 24.36, 'Sucursal a puerta'),
            ['carrier' => 'dhl', 'carrierDescription' => 'DHL', 'service' => 'ground_od', 'serviceDescription' => 'Economy Ocurre - Domicilio', 'dropOff' => 'Sucursal a puerta', 'deliveryEstimate' => null, 'deliveryDate' => null, 'totalPrice' => 275.5, 'currency' => 'MXN'],
        ], $this->settings());

        $this->assertNull($choice['option']);
        $this->assertCount(2, $choice['excluded']);
    }

    public function test_the_switch_applies_once_an_origin_branch_exists(): void
    {
        // Simula la configuración futura de una sucursal de origen.
        $withBranch = new class extends EnviaSetting
        {
            protected $table = 'envia_settings';

            public function hasOriginBranch(): bool
            {
                return true;
            }
        };
        $branchOption = $this->option('ground_od', 24.36, 'Sucursal a puerta');

        $withBranch->forceFill(['exclude_branch_pickup' => true]);
        $this->assertSame('Requiere llevar el paquete a una sucursal (excluido en el panel).', $withBranch->branchPickupBlocker($branchOption));

        $withBranch->forceFill(['exclude_branch_pickup' => false]);
        $this->assertNull($withBranch->branchPickupBlocker($branchOption));
    }

    public function test_door_to_door_and_unknown_modalities_are_never_blocked(): void
    {
        $settings = $this->settings();

        $this->assertNull($settings->branchPickupBlocker($this->option('ground', 191.4, 'Puerta a puerta')));
        $this->assertNull($settings->branchPickupBlocker($this->option('express', 300, null, 'Express')));
        $this->assertNull($settings->branchPickupBlocker($this->option('ground_do', 26.68, 'Puerta a sucursal')));
    }

    public function test_settings_cached_before_a_migration_are_read_again(): void
    {
        $settings = $this->settings();
        $stale = $settings->getAttributes();
        unset($stale['exclude_branch_delivery'], $stale['exclude_branch_pickup'], $stale['branch_required_services']);
        Cache::forever('envia.settings', $stale); // EnviaSetting::CACHE_KEY

        $current = EnviaSetting::current();

        $this->assertTrue($current->exclude_branch_delivery);
        $this->assertTrue($current->exclude_branch_pickup);
        $this->assertSame('ground', $this->select([
            $this->option('ground_do', 13.92, 'Puerta a sucursal'),
            $this->option('ground', 191.40, 'Puerta a puerta'),
        ], $current)['option']['service']);
    }

    public function test_a_learned_service_is_blocked_even_without_drop_off_information(): void
    {
        $settings = $this->settings(['branch_required_services' => ['paquetexpress:ground_xx']]);

        $choice = $this->select([
            $this->option('ground_xx', 20, null, 'Especial'),
            $this->option('ground', 191.40, 'Puerta a puerta'),
        ], $settings);

        $this->assertSame('ground', $choice['option']['service']);
        $this->assertNotNull($settings->branchPickupBlocker($this->option('ground_xx', 20, null)));
        // Otra paquetería con el mismo nombre de servicio no queda bloqueada.
        $this->assertNull($settings->branchPickupBlocker(['carrier' => 'dhl', 'service' => 'ground_xx']));
    }
}
