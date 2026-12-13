<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 7: rastreo. Cada aviso de Envia (webhook tracking.simple) o
 * consulta de respaldo (/ship/generaltrack/) queda como evento; la guía
 * guarda su estado de rastreo actual y la fecha de entrega.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('envia_tracking_events', function (Blueprint $table) {
            $table->id();
            // "wh:<X-Webhook-Id>" o "track:<guía>:<estado>": evita procesar dos veces.
            $table->string('event_key', 191)->unique();
            $table->unsignedBigInteger('envia_shipment_id')->nullable()->index();
            $table->string('tracking_number', 100)->index();
            // webhook | consulta
            $table->string('source', 10);
            $table->string('status', 60);
            $table->text('status_description')->nullable();
            $table->string('location')->nullable();
            $table->timestamp('occurred_at')->nullable();
            // applied | old | review | unmatched
            $table->string('result', 12);
            $table->text('note')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();
        });

        Schema::table('envia_shipments', function (Blueprint $table) {
            $table->string('tracking_status', 60)->nullable()->after('tracking_number');
            $table->timestamp('tracking_status_at')->nullable()->after('tracking_status');
            $table->timestamp('delivered_at')->nullable()->after('tracking_status_at');
            $table->timestamp('tracked_at')->nullable()->after('delivered_at');
            $table->text('tracking_review')->nullable()->after('tracked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('envia_tracking_events');

        Schema::table('envia_shipments', function (Blueprint $table) {
            $table->dropColumn(['tracking_status', 'tracking_status_at', 'delivered_at', 'tracked_at', 'tracking_review']);
        });
    }
};
