<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // When an app reported an identity (oidc_sub) of another person than the stored link (or for a
        // detached row) and the identity replaced it (App\Accounts\PersonRegister::followIdentity()).
        // Only for the hint in the panel; cleared by the next assign, import or detach.
        Schema::table('service_users', function (Blueprint $table) {
            $table->timestamp('link_replaced_at')->nullable()->after('link_source');
        });
    }

    public function down(): void
    {
        Schema::table('service_users', function (Blueprint $table) {
            $table->dropColumn('link_replaced_at');
        });
    }
};
