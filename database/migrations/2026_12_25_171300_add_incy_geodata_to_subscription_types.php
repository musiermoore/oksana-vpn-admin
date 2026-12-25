<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_types', function (Blueprint $table): void {
            $table->foreignId('incy_geodata_id')->nullable()->constrained('xray_routing_geodata')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('subscription_types', fn (Blueprint $table) => $table->dropConstrainedForeignId('incy_geodata_id'));
    }
};
