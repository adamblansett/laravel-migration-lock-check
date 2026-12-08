<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement("SET LOCAL statement_timeout = '15s'");

        DB::statement('CREATE INDEX idx_users_email ON users (email)');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('legacy_code');
            $table->renameColumn('phone', 'phone_number');
        });

        Schema::dropIfExists('old_sessions');
        Schema::rename('carts', 'shopping_carts');
    }
};
