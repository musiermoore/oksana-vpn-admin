<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('xray_geodata_builders', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->json('sources');
            $table->json('categories');
            $table->boolean('auto_update')->default(false);
            $table->foreignId('geodata_id')->nullable()->unique()->constrained('xray_routing_geodata')->restrictOnDelete();
            $table->string('published_version', 64)->nullable();
            $table->timestamp('last_built_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
        Schema::create('xray_geodata_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('builder_id')->constrained('xray_geodata_builders')->cascadeOnDelete();
            $table->string('version', 64);
            $table->json('manifest');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->unique(['builder_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('xray_geodata_versions');
        Schema::dropIfExists('xray_geodata_builders');
    }
};
