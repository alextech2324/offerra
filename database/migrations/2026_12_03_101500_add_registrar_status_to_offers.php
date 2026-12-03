<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('offers', function (Blueprint $table): void {
            $table->boolean('registrar_hold')->default(false)->after('cf_abuse_at');
            $table->boolean('registrar_unverified')->default(false)->after('registrar_hold');
            $table->boolean('registrar_disabled')->default(false)->after('registrar_unverified');
            $table->timestamp('registrar_checked_at')->nullable()->after('registrar_disabled');
            $table->index(['registrar_hold', 'registrar_unverified'], 'offers_registrar_whois_idx');
        });
    }

    public function down(): void
    {
        Schema::table('offers', function (Blueprint $table): void {
            $table->dropIndex('offers_registrar_whois_idx');
            $table->dropColumn([
                'registrar_hold',
                'registrar_unverified',
                'registrar_disabled',
                'registrar_checked_at',
            ]);
        });
    }
};
