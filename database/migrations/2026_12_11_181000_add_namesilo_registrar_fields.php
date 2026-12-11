<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->text('namesilo_api_key')->nullable();
            $table->string('namesilo_account_name', 80)->nullable();
        });

        Schema::table('offers', function (Blueprint $table) {
            $table->string('registrar', 20)->default('dynadot');
            $table->text('namesilo_api_key')->nullable();
            $table->string('namesilo_account_name', 80)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('user_settings', function (Blueprint $table) {
            $table->dropColumn(['namesilo_api_key', 'namesilo_account_name']);
        });

        Schema::table('offers', function (Blueprint $table) {
            $table->dropColumn(['registrar', 'namesilo_api_key', 'namesilo_account_name']);
        });
    }
};
