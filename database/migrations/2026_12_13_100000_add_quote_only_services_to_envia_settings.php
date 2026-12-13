<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Servicios de Envia que solo cotizan (la guía los rechaza con el código
 * 1172). La cotización no los marca (docs.envia.com/docs/errors-shipping-api):
 * se registran cuando Envia los rechaza, para avisarlo en las siguientes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('envia_settings', function (Blueprint $table) {
            $table->json('quote_only_services')->nullable()->after('carriers');
        });
    }

    public function down(): void
    {
        Schema::table('envia_settings', function (Blueprint $table) {
            $table->dropColumn('quote_only_services');
        });
    }
};
