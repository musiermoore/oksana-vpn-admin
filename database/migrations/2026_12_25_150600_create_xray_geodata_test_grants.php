<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('xray_geodata_test_grants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('version_id')->constrained('xray_geodata_versions')->cascadeOnDelete();
            $table->foreignId('profile_id')->unique()->constrained('xray_custom_configs')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('resource_id')->unique()->constrained('xray_routing_geodata')->cascadeOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('xray_geodata_test_grants');
    }
};
