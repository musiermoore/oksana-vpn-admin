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
        Schema::table('vless_external_subscriptions', function (Blueprint $table): void {
            $table->string('geodata_source')->default('source')->after('geodata_id');
        });

        DB::table('vless_external_subscriptions')
            ->whereNotNull('geodata_id')
            ->update(['geodata_source' => 'admin']);
    }

    public function down(): void
    {
        Schema::table('vless_external_subscriptions', function (Blueprint $table): void {
            $table->dropColumn('geodata_source');
        });
    }
};
