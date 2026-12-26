<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Stored link of a reported user to a person (App\Accounts\PersonRegister). The app syncs never
        // touch these columns. Without link_source the person is computed (oidc_sub, then email).
        Schema::table('service_users', function (Blueprint $table) {
            $table->foreignId('user_id')->nullable()->after('service_id')->constrained()->nullOnDelete();
            // auto (import by email) | manual (assigned or detached by an admin, user_id null = detached).
            $table->string('link_source', 10)->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('service_users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn('link_source');
        });
    }
};
