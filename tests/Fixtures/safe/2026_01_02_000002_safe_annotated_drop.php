<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL lock_timeout = '2s'");

        Schema::table('users', function (Blueprint $table): void {
            // @expand-contract Confirmed zero application references remain in prod
            $table->dropColumn('deprecated_token');
        });
    }
};
