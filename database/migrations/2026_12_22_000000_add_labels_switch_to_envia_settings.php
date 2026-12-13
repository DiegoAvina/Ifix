<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Interruptor del panel "Permitir comprar guías" (Tienda en línea → Envia).
 * Reemplaza ENVIA_LABELS_ENABLED del .env. Apagado por omisión. Se guarda
 * quién lo cambió y cuándo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('envia_settings', function (Blueprint $table) {
            $table->boolean('labels_enabled')->default(false)->after('notify_customers');
            $table->timestamp('labels_toggled_at')->nullable()->after('labels_enabled');
            $table->string('labels_toggled_by', 150)->nullable()->after('labels_toggled_at');
        });

        // Conserva lo que tenía el .env al migrar (ENVIA_LABELS_ENABLED ya no se lee).
        if (filter_var(env('ENVIA_LABELS_ENABLED', false), FILTER_VALIDATE_BOOLEAN)) {
            DB::table('envia_settings')->update(['labels_enabled' => true, 'labels_toggled_at' => now(), 'labels_toggled_by' => 'Migración (.env)']);
        }

        Cache::forget('envia.settings');
    }

    public function down(): void
    {
        Schema::table('envia_settings', function (Blueprint $table) {
            $table->dropColumn(['labels_enabled', 'labels_toggled_at', 'labels_toggled_by']);
        });
    }
};
