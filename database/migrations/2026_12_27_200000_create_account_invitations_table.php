<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Invitations by link (App\Accounts\Invitations): an admin or moderator creates one without an
        // address, the invited person enters and confirms it. Only the SHA-256 of the token is stored;
        // the status (open, expired, redeemed, revoked) is derived from the timestamps.
        Schema::create('account_invitations', function (Blueprint $table) {
            $table->id();
            // Null once a redeemed invitation is older than a year (invitations:prune).
            $table->string('token_hash', 64)->nullable()->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note')->nullable();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            // Optional preset (lower case): the invitation is bound to it.
            $table->string('email')->nullable();
            // Optional preset by an admin (e.g. when first.last is taken).
            $table->string('username')->nullable();
            $table->string('locale', 10)->nullable();
            $table->timestamp('expires_at')->index();
            $table->timestamp('completed_at')->nullable();
            $table->foreignId('completed_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedTinyInteger('confirmation_sent_count')->default(0);
            $table->timestamps();
        });

        // Services that get an active account automatically once the invitation is redeemed.
        Schema::create('account_invitation_service', function (Blueprint $table) {
            $table->foreignId('account_invitation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->primary(['account_invitation_id', 'service_id']);
        });

        // Preselected in new invitations (the inviter may change it per invitation).
        Schema::table('services', function (Blueprint $table) {
            $table->boolean('invitation_default')->default(false)->after('moderators_may_grant');
        });

        // The confirmation of an invitation goes through the normal registration link (Registrar::confirm()).
        Schema::table('registrations', function (Blueprint $table) {
            $table->foreignId('account_invitation_id')->nullable()->after('user_id')->constrained()->cascadeOnDelete();
            $table->string('first_name')->nullable()->after('name');
            $table->string('last_name')->nullable()->after('first_name');
        });
    }

    public function down(): void
    {
        Schema::table('registrations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('account_invitation_id');
            $table->dropColumn(['first_name', 'last_name']);
        });

        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn('invitation_default');
        });

        Schema::dropIfExists('account_invitation_service');
        Schema::dropIfExists('account_invitations');
    }
};
