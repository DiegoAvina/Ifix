<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lunar crea weight_unit con "mm" por omisión (su macro dimensions() pone
 * "mm" a todas las unidades), así que cada variante nueva nacía con una
 * unidad de longitud en el peso. Ahora nace en gramos.
 *
 * Solo cambia el valor POR OMISIÓN de la columna weight_unit: no toca
 * registros existentes ni las unidades de largo, ancho, alto o volumen.
 * Sigue siendo varchar(255) y nullable, como la creó Lunar.
 */
return new class extends Migration
{
    private function table(): string
    {
        return config('lunar.database.table_prefix').'product_variants';
    }

    public function up(): void
    {
        Schema::table($this->table(), function (Blueprint $table) {
            $table->string('weight_unit')->nullable()->default('g')->change();
        });
    }

    public function down(): void
    {
        Schema::table($this->table(), function (Blueprint $table) {
            $table->string('weight_unit')->nullable()->default('mm')->change();
        });
    }
};
