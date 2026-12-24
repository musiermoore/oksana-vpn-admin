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
        Schema::table('xray_custom_configs', function (Blueprint $table): void {
            $table->json('protocols')->nullable();
            $table->string('external_mode', 20)->default('per_node');
        });

        DB::table('xray_custom_configs')
            ->where('configuration_type', 'external_subscription')
            ->where('output_format', 'json')
            ->whereExists(fn ($query) => $query->selectRaw('1')
                ->from('xray_custom_config_outbound_groups')
                ->whereColumn('xray_custom_config_outbound_groups.xray_custom_config_id', 'xray_custom_configs.id'))
            ->update(['external_mode' => 'combined']);
    }

    public function down(): void
    {
        Schema::table('xray_custom_configs', function (Blueprint $table): void {
            $table->dropColumn(['protocols', 'external_mode']);
        });
    }
};
