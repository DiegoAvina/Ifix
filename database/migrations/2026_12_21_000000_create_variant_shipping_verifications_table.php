<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Peso y medidas verificados físicamente desde el panel (Producto → Envío).
 *
 * Una fila por variante: quién y cuándo, y la "firma" de los datos que se
 * verificaron (peso, medidas y unidades). Si después cambian, la firma ya
 * no coincide y la verificación deja de contar sola. Tabla aparte: no se
 * modifica la tabla de variantes de Lunar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('variant_shipping_verifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_variant_id')->unique();
            $table->string('signature', 255);
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->string('staff_name', 150)->nullable();
            $table->timestamp('verified_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('variant_shipping_verifications');
    }
};
