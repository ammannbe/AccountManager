<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Announcements for the apps (docs/ANNOUNCEMENTS-API.md). The status is derived from
        // publish_at (null = draft) and expires_at.
        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->uuid()->unique();
            // {"de": "…", "en": "…"}; the body is Markdown.
            $table->json('title');
            $table->json('body');
            $table->string('type', 20);
            // all | selected (announcement_service)
            $table->string('target', 20)->default('all');
            // Subset of in_app, banner, push, email (at least one).
            $table->json('channels');
            $table->timestamp('publish_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('link_url', 2048)->nullable();
            // On the local (private) disk, served by the announcements.image route.
            $table->string('image_path')->nullable();
            // When the services were told that the announcement is published (webhook); scheduled
            // announcements are announced by announcements:publish once publish_at has passed.
            $table->timestamp('announced_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index('publish_at');
        });

        Schema::create('announcement_service', function (Blueprint $table) {
            $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();

            $table->primary(['announcement_id', 'service_id']);
        });

        // Announcements a service could see and no longer sees (deleted, unpublished, other target,
        // ended early), so the API can list them as deleted since a given time.
        Schema::create('announcement_removals', function (Blueprint $table) {
            $table->id();
            $table->uuid('announcement_uuid');
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->timestamp('removed_at');

            $table->unique(['announcement_uuid', 'service_id']);
            $table->index(['service_id', 'removed_at']);
        });

        // Delivery counts the apps report for the channels they send themselves (email, push).
        Schema::create('announcement_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 20);
            // Optional id of the app's batch: reporting the same batch again replaces its counts.
            $table->string('batch', 100)->nullable();
            $table->unsignedInteger('sent')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->timestamps();

            $table->unique(['announcement_id', 'service_id', 'channel', 'batch'], 'announcement_deliveries_batch_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcement_deliveries');
        Schema::dropIfExists('announcement_removals');
        Schema::dropIfExists('announcement_service');
        Schema::dropIfExists('announcements');
    }
};
