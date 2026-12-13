<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sucursal de origen por paquetería: IFIX lleva el paquete a una sucursal
 * en los servicios "Sucursal a puerta" (dropOff = 1). Envia la recibe como
 * origin.branchCode al generar la guía (docs.envia.com/docs/drop-off-points).
 *
 *  - envia_settings.origin_branches: {"paquetexpress": {code, name, address,
 *    hours, ...}} copia de la sucursal elegida en el panel.
 *  - envia_shipments.origin_branch: sucursal usada en esa guía (instrucciones).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('envia_settings', function (Blueprint $table) {
            $table->json('origin_branches')->nullable()->after('branch_required_services');
        });

        Schema::table('envia_shipments', function (Blueprint $table) {
            $table->json('origin_branch')->nullable()->after('origin');
        });
    }

    public function down(): void
    {
        Schema::table('envia_settings', function (Blueprint $table) {
            $table->dropColumn('origin_branches');
        });

        Schema::table('envia_shipments', function (Blueprint $table) {
            $table->dropColumn('origin_branch');
        });
    }
};
