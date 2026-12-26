<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Persons without a confirmed address or identity only get services without the requirement
        // (App\Accounts\Access::allows()); existing services keep needing one.
        Schema::table('services', function (Blueprint $table) {
            $table->boolean('requires_email')->default(true)->after('requires_approval');
        });
    }

    public function down(): void
    {
        Schema::table('services', function (Blueprint $table) {
            $table->dropColumn('requires_email');
        });
    }
};
