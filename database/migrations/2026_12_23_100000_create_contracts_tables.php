<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Contracts & warranties (v1.56.0): what runs in a workspace and when it ends. Two kinds of entry in one table:
| a contract / subscription (provider, cost and cycle, the dates of the current term, notice period) and a warranty
| (bought from, bought on, warranty until, price). An entry lives in a collection (which decides who sees it) or,
| without one, is personal: only its creator sees it. Reminders are designed per entry: first one N days / weeks /
| months before the day to act, then every N days, so many times.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contract_collections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // kept when the account goes (UserDeletion hands it to the workspace owner first)
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120);
            $table->text('description')->nullable();
            $table->string('color', 9)->nullable();
            // private: creator + invited people; workspace: every member. Workspace admins always see it.
            $table->string('visibility', 16)->default('private');
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();

            $table->index(['workspace_id', 'position']);
            $table->index('created_by');
        });

        Schema::create('contract_collection_collaborators', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_collection_id')->constrained(indexName: 'contract_collection_collaborators_collection_fk')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained(indexName: 'contract_collection_collaborators_user_fk')->cascadeOnDelete();
            $table->string('role', 16)->default('viewer'); // viewer | editor
            $table->timestamps();

            $table->unique(['contract_collection_id', 'user_id'], 'contract_collection_collaborators_unique');
            // "collections I am invited to" runs on every list and every search
            $table->index('user_id', 'contract_collection_collaborators_user_index');
        });

        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // null = personal (only its creator). Collections are emptied before they are deleted (Contracts::deleteCollection)
            $table->foreignId('collection_id')->nullable()->constrained('contract_collections')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            // contract | warranty. A warranty has no cycle, renewal, notice period or cancellation (kept null / false)
            $table->string('kind', 16)->default('contract');
            $table->string('name', 160);
            $table->string('provider', 160)->nullable(); // a warranty: where it was bought
            $table->string('reference', 120)->nullable(); // customer / contract number; a warranty: serial / order number
            $table->decimal('amount', 12, 2)->nullable();
            $table->char('currency', 3)->default('EUR'); // ISO 4217
            // 1 monthly, 3 quarterly, 6 half-yearly, 12 yearly, 24 every two years; null = paid once
            $table->unsignedSmallInteger('cycle_months')->nullable();
            $table->date('start_date')->nullable();
            // the day the current term ends: it expires or renews then
            $table->date('end_date')->nullable();
            $table->boolean('auto_renews')->default(false);
            // how many days before end_date it must be cancelled
            $table->unsignedInteger('notice_days')->nullable();
            // Reminders. The first one comes `reminder_amount` `reminder_unit` (days | weeks | months) before the day to
            // act (end_date - notice_days; a warranty: end_date); null amount = no reminder. Then every
            // `reminder_repeat_days` days (null = only once), `reminder_times` in total.
            $table->unsignedSmallInteger('reminder_amount')->nullable();
            $table->string('reminder_unit', 8)->nullable();
            $table->unsignedSmallInteger('reminder_repeat_days')->nullable();
            $table->unsignedSmallInteger('reminder_times')->default(1);
            // "Stop reminding me": the end date of the term they were stopped for. Another term reminds again.
            $table->date('reminders_stopped_for')->nullable();
            // the latest reminder that went out: for which term (its end date) and which one of the series (1-based)
            $table->date('last_reminder_for')->nullable();
            $table->unsignedSmallInteger('last_reminder_number')->nullable();
            // it has been cancelled and ends on end_date
            $table->date('cancelled_at')->nullable();
            $table->string('url', 2000)->nullable(); // portal / login link, http(s) only
            $table->string('payment_method', 80)->nullable();
            $table->text('notes')->nullable();
            // the scanned contract in Documents; the link goes when the document is deleted
            $table->foreignId('document_id')->nullable()->constrained('documents')->nullOnDelete();
            $table->timestamps();

            $table->index(['workspace_id', 'collection_id']);
            $table->index('collection_id');
            $table->index(['workspace_id', 'created_by']);
            // the daily renewals: auto-renewing contracts whose term is over
            $table->index(['auto_renews', 'end_date']);
            // the hourly reminder run asks for a range of end dates; account deletion looks entries up by creator
            $table->index('end_date');
            $table->index('created_by');
            $table->index('document_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contracts');
        Schema::dropIfExists('contract_collection_collaborators');
        Schema::dropIfExists('contract_collections');
    }
};
