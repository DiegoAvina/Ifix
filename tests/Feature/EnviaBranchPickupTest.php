<?php

namespace Tests\Feature;

use App\Exceptions\Shipping\EnviaException;
use App\Filament\Pages\EnviaSettingsPage;
use App\Models\Shipping\EnviaQuote;
use App\Models\Shipping\EnviaSetting;
use App\Services\Shipping\Envia\CarrierSelector;
use App\Services\Shipping\Envia\EnviaClient;
use App\Services\Shipping\Envia\ServiceModality;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;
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
        $this->assertSame('Requiere llevar el paquete a una sucursal y IFIX no tiene sucursal de origen configurada para esta paquetería.', $why['Ground_od']);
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

    private const GDL01 = ['code' => 'GDL01', 'name' => 'GUADALAJARA', 'address' => 'CALZADA GONZÁLEZ GALLO, 535, GUADALAJARA, C.P. 44460', 'postal_code' => '44460', 'city' => 'GUADALAJARA', 'hours' => null];

    public function test_the_switch_applies_once_an_origin_branch_exists(): void
    {
        $settings = $this->settings(['origin_branches' => ['paquetexpress' => self::GDL01]]);
        $branchOption = $this->option('ground_od', 24.36, 'Sucursal a puerta');

        $this->assertTrue($settings->hasOriginBranch('paquetexpress'));
        $this->assertTrue($settings->hasOriginBranch('Paquetexpress'));
        $this->assertSame('GDL01', $settings->originBranch('paquetexpress')['code']);

        // Encendido (por omisión): con sucursal, sigue fuera de la selección.
        $this->assertSame('Requiere llevar el paquete a una sucursal (excluido en el panel).', $settings->branchPickupBlocker($branchOption));

        $settings->exclude_branch_pickup = false;
        $this->assertNull($settings->branchPickupBlocker($branchOption));

        // La sucursal es por paquetería: DHL sin sucursal sigue bloqueado.
        $dhl = ['carrier' => 'dhl', 'service' => 'ground_od', 'dropOff' => 'Sucursal a puerta'];
        $this->assertFalse($settings->hasOriginBranch('dhl'));
        $this->assertStringContainsString('no tiene sucursal de origen configurada', $settings->branchPickupBlocker($dhl));
    }

    public function test_with_a_branch_and_the_switch_off_selection_uses_branch_pickup_and_says_where(): void
    {
        $settings = $this->settings(['origin_branches' => ['paquetexpress' => self::GDL01], 'exclude_branch_pickup' => false]);

        $choice = $this->select([
            $this->option('ground_od', 24.36, 'Sucursal a puerta'),
            $this->option('ground', 191.40, 'Puerta a puerta'),
        ], $settings);

        $this->assertSame('ground_od', $choice['option']['service']);
        $this->assertSame('GDL01', $choice['candidates'][0]['branch']);
        $this->assertNull($choice['candidates'][1]['branch']);
    }

    // ── Sucursales de Envia (GET /branches/{carrier}/MX) ────────────────

    private function fakeBranches(): void
    {
        config(['envia.queries_url' => 'https://queries.test.envia.com', 'envia.token' => null]);
        Http::preventStrayRequests();
        Http::fake([
            'queries.test.envia.com/branches/paquetexpress/MX*' => Http::response([
                ['branch_id' => 'GDL04', 'branch_code' => 'GDL04', 'branch_type' => 1, 'reference' => 'GUADALAJARA TONALA', 'distance' => 7.51, 'hours' => [],
                    'address' => ['city' => 'TONALA', 'state' => 'JA', 'number' => '', 'street' => 'PERIFERICO ORIENTE, 399', 'locality' => 'TONALA', 'postalCode' => '45400', 'admission' => true, 'delivery' => true]],
                ['branch_id' => 'GDL01', 'branch_code' => 'GDL01', 'branch_type' => 1, 'reference' => 'GUADALAJARA', 'distance' => 7.55, 'hours' => 'L-V 9:00-18:00',
                    'address' => ['city' => 'GUADALAJARA', 'state' => 'JA', 'number' => '', 'street' => 'CALZADA GONZÁLEZ GALLO, 535', 'locality' => 'GUADALAJARA', 'postalCode' => '44460', 'admission' => true, 'delivery' => true]],
                // Solo entrega (no recibe paquetes del remitente): se descarta.
                ['branch_id' => 'GDL99', 'branch_code' => 'GDL99', 'branch_type' => 1, 'reference' => 'SOLO ENTREGA', 'distance' => 3,
                    'address' => ['city' => 'GUADALAJARA', 'postalCode' => '44100', 'admission' => false, 'delivery' => true]],
                ['branch_id' => null, 'reference' => 'SIN CÓDIGO'],
            ]),
            'queries.test.envia.com/branches/dhl/MX*' => Http::response(['statusCode' => 400, 'error' => 'Bad Request', 'message' => 'Invalid Action'], 400),
        ]);
    }

    public function test_client_lists_branches_that_receive_packages(): void
    {
        $this->fakeBranches();

        $branches = app(EnviaClient::class)->originBranches('paquetexpress', '44720');

        $this->assertSame(['GDL04', 'GDL01'], array_column($branches, 'code'));
        $this->assertSame('GUADALAJARA', $branches[1]['name']);
        $this->assertSame('CALZADA GONZÁLEZ GALLO, 535, GUADALAJARA, C.P. 44460', $branches[1]['address']);
        $this->assertSame('L-V 9:00-18:00', $branches[1]['hours']);
        $this->assertNull($branches[0]['hours']); // [] en Envia: no se inventa
        $this->assertSame(7.5, $branches[0]['distance_km']);

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://queries.test.envia.com/branches/paquetexpress/MX?')
            && $r['zipcode'] === '44720' && (int) $r['type'] === 1 && ! $r->hasHeader('Authorization'));

        $this->expectException(EnviaException::class);
        app(EnviaClient::class)->originBranches('dhl', '44720');
    }

    public function test_panel_saves_a_branch_from_the_envia_list(): void
    {
        $this->seed(DatabaseSeeder::class);
        $this->fakeBranches();
        $this->settings(['carriers' => ['paquetexpress', 'dhl'], 'sender_postcode' => '44720', 'sender_city' => 'Guadalajara', 'sender_state' => 'JA']);
        $this->actingAs(Staff::query()->create(['first_name' => 'Diego', 'last_name' => 'IFIX', 'email' => 'staff@example.com', 'password' => bcrypt('password'), 'admin' => true]), 'staff');

        Livewire::test(EnviaSettingsPage::class)
            ->assertSee('Sucursales de origen')
            ->assertSee('Sucursal Paquetexpress')
            ->fillForm(['origin_branch_codes' => ['paquetexpress' => 'GDL01']])
            ->call('save')
            ->assertNotified('Configuración de Envia guardada');

        $saved = EnviaSetting::current()->originBranch('paquetexpress');
        $this->assertSame('GDL01', $saved['code']);
        $this->assertSame('L-V 9:00-18:00', $saved['hours']);
        $this->assertFalse(EnviaSetting::current()->hasOriginBranch('dhl'));

        // Un código que Envia no devuelve no se guarda (y no cambia lo anterior).
        Livewire::test(EnviaSettingsPage::class)
            ->fillForm(['origin_branch_codes' => ['paquetexpress' => 'GDL99']])
            ->call('save')
            ->assertNotified('No se guardó la sucursal de Paquetexpress');
        $this->assertSame('GDL01', EnviaSetting::current()->originBranch('paquetexpress')['code']);

        // Vaciarlo quita la sucursal.
        Livewire::test(EnviaSettingsPage::class)
            ->fillForm(['origin_branch_codes' => ['paquetexpress' => null]])
            ->call('save');
        $this->assertFalse(EnviaSetting::current()->hasOriginBranch('paquetexpress'));
    }

    public function test_numeric_drop_off_type_wins_over_the_text(): void
    {
        $this->assertSame(['origin' => 'branch', 'destination' => 'door'], ServiceModality::of(['dropOffType' => 1, 'dropOff' => 'Puerta a puerta']));
        $this->assertSame(['origin' => 'door', 'destination' => 'door'], ServiceModality::of(['dropOffType' => 0, 'serviceDescription' => 'Ocurre - domicilio']));
        $this->assertSame(['origin' => 'door', 'destination' => 'branch'], ServiceModality::of(['dropOffType' => 2]));
        $this->assertSame(['origin' => 'branch', 'destination' => 'branch'], ServiceModality::of(['dropOffType' => 3]));
        // Código desconocido o ausente: se usa el texto.
        $this->assertSame(['origin' => 'branch', 'destination' => 'door'], ServiceModality::of(['dropOffType' => 9, 'dropOff' => 'Sucursal a puerta']));
        $this->assertSame(['origin' => 'branch', 'destination' => 'door'], ServiceModality::of(['dropOffType' => null, 'dropOff' => 'Sucursal a puerta']));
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
