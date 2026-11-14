<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Users the apps report (docs/SERVICE-USERS-API.md), also local ones without an account here.
        Schema::create('service_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            // The app's own user id.
            $table->string('external_id', 100);
            // Lower case, matched case-insensitively against users.email.
            $table->string('email');
            $table->string('name')->nullable();
            $table->string('oidc_sub')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('external_created_at')->nullable();
            // Last time the app reported the user; a complete full sync removes older ones.
            $table->timestamp('synced_at');
            $table->timestamps();

            $table->unique(['service_id', 'external_id']);
            $table->index(['service_id', 'synced_at']);
            $table->index('oidc_sub');
            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('service_users');
    }
};
