<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vless_external_subscriptions', function (Blueprint $table): void {
            $table->boolean('health_check_enabled')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('vless_external_subscriptions', fn (Blueprint $table) => $table->dropColumn('health_check_enabled'));
    }
};
