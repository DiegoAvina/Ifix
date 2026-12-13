<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guías de Envia: cada intento de compra es un registro (historial de
 * operaciones). "active_order_id" es único: la base de datos impide dos
 * guías activas (pendiente, por verificar o generada) para un pedido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('envia_shipments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('active_order_id')->nullable()->unique();
            $table->unsignedBigInteger('envia_quote_id')->nullable()->index();
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->string('status', 20)->index();

            // Lo que se pidió (de la cotización elegida).
            $table->string('carrier', 50);
            $table->string('service', 100);
            $table->json('option');
            $table->decimal('quoted_price', 10, 2);
            $table->string('currency', 3)->default('MXN');
            $table->json('box');
            $table->decimal('weight_kg', 8, 3);
            $table->json('origin');
            $table->json('destination');
            $table->string('order_reference', 100)->nullable();

            // Lo que respondió Envia.
            $table->string('tracking_number', 100)->nullable()->index();
            $table->string('folio', 100)->nullable();
            $table->unsignedBigInteger('envia_shipment_id')->nullable();
            $table->text('track_url')->nullable();
            $table->text('label_url')->nullable();
            $table->string('label_path')->nullable();
            $table->decimal('total_price', 10, 2)->nullable();
            $table->decimal('current_balance', 12, 2)->nullable();
            $table->text('error_message')->nullable();
            $table->integer('error_code')->nullable();

            // Verificación de intentos ambiguos (búsqueda en Envia).
            $table->json('verification')->nullable();

            $table->json('events')->nullable();
            $table->boolean('sandbox')->default(true);
            $table->timestamp('requested_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('envia_shipments');
    }
};
