<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Link to the customer in Quitto (docs/QUITTO.md); one customer belongs to one user at most.
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('quitto_customer_id')->nullable()->unique()->after('billing_country');
        });

        // Local copy of the Quitto invoices of linked users, updated by webhooks and quitto:sync.
        Schema::create('quitto_invoices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('quitto_id')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('quitto_customer_id');
            $table->string('number', 50);
            $table->string('title')->nullable();
            $table->string('currency', 3);
            $table->bigInteger('total_cents');
            // Quitto: created | sent | paid (open and overdue are derived from sent and due_at).
            $table->string('status', 20);
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('reminded_at')->nullable();
            // updated_at in Quitto: older webhook bodies and sync results never overwrite newer ones.
            $table->timestamp('remote_updated_at')->nullable();
            // Only a few display fields (VAT, QR reference), never the positions or customer data.
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'due_at']);
        });

        // Processed webhook deliveries (X-Quitto-Delivery): retries reuse the id. Pruned after 30 days.
        Schema::create('quitto_webhook_deliveries', function (Blueprint $table) {
            $table->id();
            $table->string('delivery_id', 100)->unique();
            $table->string('event', 50);
            $table->unsignedBigInteger('quitto_invoice_id')->nullable();
            // processed | ignored
            $table->string('result', 20);
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quitto_webhook_deliveries');
        Schema::dropIfExists('quitto_invoices');

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['quitto_customer_id']);
            $table->dropColumn('quitto_customer_id');
        });
    }
};
