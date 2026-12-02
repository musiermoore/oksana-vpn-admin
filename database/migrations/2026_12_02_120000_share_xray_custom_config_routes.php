<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('xray_routings', function (Blueprint $table): void {
            $table->string('outbound', 32)->nullable()->change();
        });

        Schema::create('xray_custom_config_routing', function (Blueprint $table): void {
            $table->foreignId('xray_custom_config_id')->constrained()->cascadeOnDelete();
            $table->foreignId('xray_routing_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sort_order');
            $table->string('mode', 16)->default('explicit');
            $table->primary(['xray_custom_config_id', 'xray_routing_id'], 'xray_cc_routing_pk');
        });
    }

    public function down(): void
    {
        // The old table and column retain their pre-migration values for rollback.
        Schema::dropIfExists('xray_custom_config_routing');
        DB::table('xray_routings')->whereNull('outbound')->delete();

        Schema::table('xray_routings', function (Blueprint $table): void {
            $table->string('outbound', 32)->nullable(false)->change();
        });
    }
};
