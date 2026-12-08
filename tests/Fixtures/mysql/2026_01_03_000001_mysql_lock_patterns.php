<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('SET SESSION lock_wait_timeout = 2');

        Schema::table('payments', function (Blueprint $table): void {
            $table->index('reference_id');
        });

        DB::statement('CREATE INDEX idx_payments_status ON payments (status)');
    }
};
