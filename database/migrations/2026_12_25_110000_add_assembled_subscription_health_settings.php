<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('subscription_types', function (Blueprint $table): void {
            $table->json('health_tests')->nullable();
            $table->json('health_overrides')->nullable();
        });
        Schema::table('subscription_profile_health_checks', function (Blueprint $table): void {
            $table->string('group_name')->nullable();
            $table->uuid('run_token')->nullable();
            $table->string('profile_fingerprint', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('subscription_profile_health_checks', fn (Blueprint $table) => $table->dropColumn(['group_name', 'run_token', 'profile_fingerprint']));
        Schema::table('subscription_types', fn (Blueprint $table) => $table->dropColumn(['health_tests', 'health_overrides']));
    }
};
