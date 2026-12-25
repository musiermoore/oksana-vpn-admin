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
            $table->json('response_headers')->nullable();
        });
        Schema::table('user_connected_devices', function (Blueprint $table): void {
            $table->string('client_version', 64)->nullable()->after('user_agent');
            $table->string('connection_route', 80)->change();
        });
    }

    public function down(): void
    {
        Schema::table('subscription_types', fn (Blueprint $table) => $table->dropColumn('response_headers'));
        // Keep the widened route column to preserve existing sub.<slug> history on rollback.
        Schema::table('user_connected_devices', fn (Blueprint $table) => $table->dropColumn('client_version'));
    }
};
