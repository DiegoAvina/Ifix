<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Envia.com, etapa 3 (cotizaciones desde el panel; ver docs/envia.md):
 *
 *  - shipping_boxes: cajas con medidas reales que el personal elige al
 *    cotizar (Envia exige largo, ancho, alto y peso de cada paquete).
 *  - envia_settings: una sola fila con el remitente, las paqueterías a
 *    cotizar y el costo de manejo (caja, cinta…) para calcular el costo real.
 *  - envia_quotes: historial de cotizaciones por pedido, con lo que pagó
 *    el cliente de envío en ese momento para comparar.
 *
 * No toca las tablas de tarifas del checkout (shipping_zones, shipping_settings).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipping_boxes', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->decimal('length_cm', 8, 2);
            $table->decimal('width_cm', 8, 2);
            $table->decimal('height_cm', 8, 2);
            // Peso de la caja vacía (se suma al de los productos).
            $table->decimal('weight_kg', 8, 3)->default(0);
            // Peso máximo recomendado con productos (solo para advertir).
            $table->decimal('max_weight_kg', 8, 3)->nullable();
            $table->boolean('active')->default(true);
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('envia_settings', function (Blueprint $table) {
            $table->id();
            // Remitente: todo opcional para cotizar (Envia solo pide C.P.,
            // ciudad y estado del origen); completo para generar guías.
            $table->string('sender_name')->nullable();
            $table->string('sender_company')->nullable();
            $table->string('sender_email')->nullable();
            $table->string('sender_phone', 30)->nullable();
            $table->string('sender_street')->nullable();
            $table->string('sender_number', 30)->nullable();
            $table->string('sender_district')->nullable();
            $table->string('sender_city')->nullable();
            // Clave de estado de Envia (2 o 3 letras, p. ej. JA).
            $table->string('sender_state', 3)->nullable();
            $table->string('sender_postcode', 10)->nullable();
            $table->string('sender_reference')->nullable();
            // Identificadores de paquetería de Envia (p. ej. ["fedex","estafeta"]).
            $table->json('carriers')->nullable();
            $table->string('package_content')->default('Productos para detallado automotriz');
            // Costo propio por envío (caja, cinta, relleno…) para el costo real.
            $table->decimal('handling_cost', 10, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('envia_quotes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->unsignedBigInteger('shipping_box_id')->nullable();
            // Copia de la caja al cotizar (nombre y medidas), por si luego cambia.
            $table->json('box');
            $table->decimal('weight_kg', 8, 3);
            $table->decimal('products_weight_kg', 8, 3);
            $table->json('warnings')->nullable();
            $table->json('origin');
            $table->json('destination');
            // Envío que pagó el cliente (shipping_total del pedido) y costo de manejo vigente.
            $table->decimal('customer_paid', 10, 2)->default(0);
            $table->decimal('handling_cost', 10, 2)->default(0);
            $table->json('options');
            $table->json('carrier_errors')->nullable();
            $table->decimal('cheapest_price', 10, 2)->nullable();
            $table->boolean('sandbox')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('envia_quotes');
        Schema::dropIfExists('envia_settings');
        Schema::dropIfExists('shipping_boxes');
    }
};
