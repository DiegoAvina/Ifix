<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pruebas con datos estimados separadas de la operación real.
 *
 *  - shipping_boxes.is_test: caja SIMULADA. La operación real nunca la usa
 *    y no permite comprar guías. Las cajas existentes quedan como reales.
 *  - envia_quotes.purpose: "order" (cotización de un pedido) o "test"
 *    (cotización de prueba en sandbox, sin pedido). Las de prueba nunca
 *    sirven para comprar una guía.
 *  - envia_quotes.data_trust / envia_preparations.data_trust: confianza
 *    de los datos del paquete (verificado / estimado / incompleto).
 *  - envia_quotes.scenario / decision: escenario y resultado de la prueba.
 *
 * No modifica registros existentes (solo valores por omisión nuevos).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shipping_boxes', function (Blueprint $table) {
            $table->boolean('is_test')->default(false)->after('active');
        });

        Schema::table('envia_quotes', function (Blueprint $table) {
            $table->unsignedBigInteger('order_id')->nullable()->change();
            $table->string('purpose', 10)->default('order')->after('order_id')->index();
            $table->string('data_trust', 12)->nullable()->after('purpose');
            $table->json('scenario')->nullable()->after('options');
            $table->json('decision')->nullable()->after('scenario');
        });

        Schema::table('envia_preparations', function (Blueprint $table) {
            $table->string('data_trust', 12)->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('envia_preparations', function (Blueprint $table) {
            $table->dropColumn('data_trust');
        });

        Schema::table('envia_quotes', function (Blueprint $table) {
            $table->dropIndex(['purpose']);
            $table->dropColumn(['purpose', 'data_trust', 'scenario', 'decision']);
        });

        Schema::table('shipping_boxes', function (Blueprint $table) {
            $table->dropColumn('is_test');
        });
    }
};
