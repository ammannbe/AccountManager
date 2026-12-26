<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Off only for invitations whose services all need no address (e.g. Emby): the invited person
        // gets a listed person right on the join page and sets the service password there, without
        // a confirmation mail. Existing invitations keep the email confirmation.
        Schema::table('account_invitations', function (Blueprint $table) {
            $table->boolean('requires_email')->default(true)->after('username');
        });
    }

    public function down(): void
    {
        Schema::table('account_invitations', function (Blueprint $table) {
            $table->dropColumn('requires_email');
        });
    }
};
