<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('proxy_servers', function (Blueprint $table): void {
            if (! Schema::hasColumn('proxy_servers', 'role')) {
                $table->string('role', 20)->default('pool')->after('is_active');
            }
        });
    }

    public function down(): void
    {
        Schema::table('proxy_servers', function (Blueprint $table): void {
            if (Schema::hasColumn('proxy_servers', 'role')) {
                $table->dropColumn('role');
            }
        });
    }
};
