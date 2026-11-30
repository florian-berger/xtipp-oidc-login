<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per provider: are new registrations approved automatically? Existing providers keep the approval by an admin.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('plugin_oidc_providers') && !Schema::hasColumn('plugin_oidc_providers', 'auto_approve')) {
            Schema::table('plugin_oidc_providers', function (Blueprint $table) {
                $table->boolean('auto_approve')->default(false)->after('active');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('plugin_oidc_providers', 'auto_approve')) {
            Schema::table('plugin_oidc_providers', function (Blueprint $table) {
                $table->dropColumn('auto_approve');
            });
        }
    }
};
