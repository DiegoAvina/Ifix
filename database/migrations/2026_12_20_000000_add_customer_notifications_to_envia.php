<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 8: avisos al cliente por correo cuando el rastreo cambia el pedido
 * a "Enviado" o "Entregado".
 *
 *  - envia_settings.notify_customers: interruptor "Avisar al cliente por
 *    correo" (apagado por defecto).
 *  - envia_shipments.customer_*_notified_at: cuándo se mandó cada aviso.
 *    Un solo correo de cada tipo por guía, aunque el mismo estado llegue
 *    por el webhook y por la consulta.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('envia_settings', function (Blueprint $table) {
            $table->boolean('notify_customers')->default(false)->after('origin_branches');
        });

        Schema::table('envia_shipments', function (Blueprint $table) {
            $table->timestamp('customer_dispatched_notified_at')->nullable()->after('tracking_review');
            $table->timestamp('customer_delivered_notified_at')->nullable()->after('customer_dispatched_notified_at');
        });
    }

    public function down(): void
    {
        Schema::table('envia_settings', function (Blueprint $table) {
            $table->dropColumn('notify_customers');
        });

        Schema::table('envia_shipments', function (Blueprint $table) {
            $table->dropColumn(['customer_dispatched_notified_at', 'customer_delivered_notified_at']);
        });
    }
};
