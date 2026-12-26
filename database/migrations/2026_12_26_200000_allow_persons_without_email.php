<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Persons without an address are only listed: no login, no identity, only services that do
        // not need an address. The unique index stays; MariaDB and SQLite allow several NULLs.
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
        });

        // The apps' contract still requires an address (docs/SERVICE-USERS-API.md); later connectors
        // (e.g. Emby) report users without one.
        Schema::table('service_users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Fails while persons without an address exist; give them one or delete them first.
        Schema::table('service_users', function (Blueprint $table) {
            $table->string('email')->nullable(false)->change();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable(false)->change();
        });
    }
};
