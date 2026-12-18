<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mm_approvals', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id')->index();
            $table->string('approvable_type', 32); // 'quote' | 'invoice'
            $table->unsignedInteger('approvable_id');
            $table->string('status', 32)->default('draft')->index(); // draft | pending_approval | approved | rejected
            $table->string('source', 32)->default('manual'); // manual | ai_agent | twenty_crm
            $table->string('crm_reference')->nullable();
            $table->text('meeting_notes')->nullable();
            $table->text('ai_rationale')->nullable();
            $table->json('ai_recommendations')->nullable();
            $table->unsignedInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_notes')->nullable();
            $table->timestamps();

            $table->unique(['approvable_type', 'approvable_id'], 'mm_approvals_entity_unique');
        });

        Schema::create('mm_payment_plans', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id')->index();
            $table->unsignedInteger('invoice_id')->nullable()->index();
            $table->unsignedInteger('quote_id')->nullable()->index();
            $table->string('name');
            $table->string('template', 32)->default('50_50'); // 50_50 | 30_40_30 | monthly_3 | monthly_6 | custom
            $table->decimal('total_amount', 15, 2);
            $table->unsignedInteger('installments_count');
            $table->string('status', 32)->default('active')->index(); // active | completed | cancelled
            $table->timestamps();
        });

        Schema::create('mm_payment_plan_installments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_plan_id')->constrained('mm_payment_plans')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('label');
            $table->decimal('amount', 15, 2);
            $table->date('due_date');
            $table->string('status', 32)->default('pending')->index(); // pending | paid | overdue
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('reminder_sent_at')->nullable();
            $table->timestamps();
        });

        Schema::create('mm_split_bills', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id')->index();
            $table->unsignedInteger('source_invoice_id')->nullable()->index();
            $table->unsignedInteger('source_quote_id')->nullable()->index();
            $table->string('title');
            $table->decimal('total_amount', 15, 2);
            $table->string('split_mode', 16)->default('percentage'); // percentage | fixed
            $table->string('status', 32)->default('draft')->index(); // draft | active | partially_paid | completed
            $table->timestamps();
        });

        Schema::create('mm_split_bill_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('split_bill_id')->constrained('mm_split_bills')->cascadeOnDelete();
            $table->unsignedInteger('client_id')->index();
            $table->unsignedInteger('child_invoice_id')->nullable()->index();
            $table->decimal('percentage', 7, 4)->nullable();
            $table->decimal('amount', 15, 2);
            $table->string('status', 32)->default('pending'); // pending | invoiced | paid
            $table->timestamps();
        });

        Schema::create('mm_retainer_alerts', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('company_id')->index();
            $table->unsignedInteger('client_id')->index();
            $table->decimal('min_balance', 15, 2)->default(250.00);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_alerted_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'client_id'], 'mm_retainer_company_client_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mm_retainer_alerts');
        Schema::dropIfExists('mm_split_bill_allocations');
        Schema::dropIfExists('mm_split_bills');
        Schema::dropIfExists('mm_payment_plan_installments');
        Schema::dropIfExists('mm_payment_plans');
        Schema::dropIfExists('mm_approvals');
    }
};
