<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Etapa 5: preparación automática del envío al confirmarse el pago
 * (caja, peso, cotización y opción elegida). Una por pedido.
 * Criterios de selección configurables en envia_settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('envia_preparations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            // pending | quoting | ready | needs_review | failed | skipped
            $table->string('status', 20)->index();
            $table->unsignedBigInteger('envia_quote_id')->nullable();
            $table->unsignedBigInteger('shipping_box_id')->nullable();
            $table->decimal('weight_kg', 8, 3)->nullable();
            $table->string('strategy', 20)->nullable();
            $table->unsignedInteger('selected_index')->nullable();
            $table->json('selected_option')->nullable();
            $table->json('review_reasons')->nullable();
            $table->json('decision')->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('runs')->default(0);
            $table->unsignedBigInteger('staff_id')->nullable();
            $table->timestamp('prepared_at')->nullable();
            $table->timestamps();
        });

        Schema::table('envia_settings', function (Blueprint $table) {
            $table->boolean('auto_prepare')->default(true)->after('handling_cost');
            $table->string('selection_strategy', 20)->default('cheapest')->after('auto_prepare');
            $table->json('excluded_services')->nullable()->after('selection_strategy');
            $table->boolean('exclude_branch_delivery')->default(true)->after('excluded_services');
            $table->decimal('max_label_price', 10, 2)->nullable()->after('exclude_branch_delivery');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('envia_preparations');

        Schema::table('envia_settings', function (Blueprint $table) {
            $table->dropColumn(['auto_prepare', 'selection_strategy', 'excluded_services', 'exclude_branch_delivery', 'max_label_price']);
        });
    }
};
