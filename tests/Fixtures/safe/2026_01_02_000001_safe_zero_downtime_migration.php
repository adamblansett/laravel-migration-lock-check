<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('external_ref')
                ->nullable();
            $table->string('channel')
                ->default('web');
            $table->foreignId('team_id')
                ->nullable()
                ->constrained()
                ->index();
        });

        DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_orders_channel ON orders (channel)');
    }

    public function down(): void
    {
        Schema::dropIfExists('orders_temp');
    }
};
