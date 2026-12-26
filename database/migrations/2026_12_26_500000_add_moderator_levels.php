<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // App\Enums\ModeratorLevel (1-3, cumulative); null = no moderator. Admins never have a level.
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedTinyInteger('moderator_level')->nullable()->after('is_admin');
        });

        // Moderators may only grant or approve access to services an admin released for them.
        Schema::table('services', function (Blueprint $table) {
            $table->boolean('moderators_may_grant')->default(false)->after('requires_email');
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn('moderators_may_grant');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('moderator_level');
        });
    }
};
