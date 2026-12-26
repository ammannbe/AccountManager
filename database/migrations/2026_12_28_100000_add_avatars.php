<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One square JPEG per person on the private disk (App\Avatars\Avatars). The path is random (no
        // names in it); the consent time is null for pictures taken over from a service until an admin
        // confirms it, and only pictures with consent are sent to the identity provider and the services.
        Schema::table('users', function (Blueprint $table) {
            $table->string('avatar_path')->nullable()->after('username');
            $table->timestamp('avatar_updated_at')->nullable()->after('avatar_path');
            $table->timestamp('avatar_consent_at')->nullable()->after('avatar_updated_at');
            $table->string('avatar_source', 16)->nullable()->after('avatar_consent_at');
        });

        // Log of the distribution to the identity provider and the services (App\Jobs\SyncAvatar).
        Schema::create('avatar_syncs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('target', 32);
            $table->foreignId('service_account_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('action', 16);
            $table->string('avatar_version')->nullable();
            $table->string('status', 16)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->text('message')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'target', 'service_account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('avatar_syncs');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['avatar_path', 'avatar_updated_at', 'avatar_consent_at', 'avatar_source']);
        });
    }
};
