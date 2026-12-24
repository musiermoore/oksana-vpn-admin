<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('xray_custom_configs', function (Blueprint $table): void {
            $table->string('configuration_type', 32)->default('custom');
            $table->string('output_format', 8)->default('json');
            $table->boolean('preserve_source_json')->default(false);
            $table->boolean('include_in_legacy')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('xray_custom_configs', function (Blueprint $table): void {
            $table->dropColumn(['configuration_type', 'output_format', 'preserve_source_json', 'include_in_legacy']);
        });
    }
};
