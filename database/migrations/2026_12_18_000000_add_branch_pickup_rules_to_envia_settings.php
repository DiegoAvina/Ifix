<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Servicios que exigen llevar el paquete a una sucursal de origen
 * ("Sucursal a puerta"). IFIX no tiene sucursal de origen configurada:
 * no se compran. Prueba en sandbox: error 1127.
 *
 *  - exclude_branch_pickup: preferencia del panel (encendida). Aunque se
 *    apague, sin sucursal de origen configurada siguen bloqueados.
 *  - branch_required_services: "paqueteria:servicio" que Envia rechazó
 *    por falta de sucursal (aprendidos del 1127, uno por servicio).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('envia_settings', function (Blueprint $table) {
            $table->boolean('exclude_branch_pickup')->default(true)->after('exclude_branch_delivery');
            $table->json('branch_required_services')->nullable()->after('quote_only_services');
        });
    }

    public function down(): void
    {
        Schema::table('envia_settings', function (Blueprint $table) {
            $table->dropColumn(['exclude_branch_pickup', 'branch_required_services']);
        });
    }
};
