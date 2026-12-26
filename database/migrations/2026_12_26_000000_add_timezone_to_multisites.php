<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('s_multisites') && !Schema::hasColumn('s_multisites', 'timezone')) {
            Schema::table('s_multisites', function (Blueprint $table) {
                // IANA name; null: the site_timezone of the system configuration.
                $table->string('timezone', 64)->nullable();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('s_multisites') && Schema::hasColumn('s_multisites', 'timezone')) {
            Schema::table('s_multisites', function (Blueprint $table) {
                $table->dropColumn('timezone');
            });
        }
    }
};
