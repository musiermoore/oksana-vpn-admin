<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('is_free_source_user')->default(false);
        });

        Schema::table('subscription_types', function (Blueprint $table): void {
            $table->foreignId('free_source_user_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('subscription_types', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('free_source_user_id');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('is_free_source_user');
        });
    }
};
