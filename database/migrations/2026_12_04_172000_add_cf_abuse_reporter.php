<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cloudflare_abuse_reports', function (Blueprint $table) {
            $table->string('reporter_kind', 16)->default('anonymous')->after('status');
            $table->string('reporter_label', 120)->nullable()->after('reporter_kind');
        });

        Schema::table('offers', function (Blueprint $table) {
            $table->string('cf_abuse_reporter', 120)->nullable()->after('cf_abuse_at');
        });
    }

    public function down(): void
    {
        Schema::table('cloudflare_abuse_reports', function (Blueprint $table) {
            $table->dropColumn(['reporter_kind', 'reporter_label']);
        });

        Schema::table('offers', function (Blueprint $table) {
            $table->dropColumn('cf_abuse_reporter');
        });
    }
};
