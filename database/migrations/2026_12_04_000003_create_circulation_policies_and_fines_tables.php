<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasSchools = Schema::hasTable('schools');

        if (! Schema::hasTable('library_circulation_policies')) {
            Schema::create('library_circulation_policies', function (Blueprint $table) use ($hasSchools): void {
                $table->id();
                if ($hasSchools) {
                    $table->foreignId('school_id')->nullable()->constrained('schools')->cascadeOnDelete();
                } else {
                    $table->unsignedBigInteger('school_id')->nullable();
                }
                $table->string('patron_group', 40)->default('default');
                $table->string('material_type', 32)->default('default');
                $table->unsignedSmallInteger('max_active_loans')->default(3);
                $table->unsignedSmallInteger('loan_days')->default(7);
                $table->unsignedTinyInteger('max_renewals')->default(1);
                $table->unsignedSmallInteger('renewal_days')->default(7);
                $table->unsignedTinyInteger('grace_period_days')->default(0);
                $table->decimal('daily_fine_rate', 8, 2)->default(5.00);
                $table->decimal('max_fine_amount', 10, 2)->nullable()->default(500.00);
                $table->decimal('lost_item_fee', 10, 2)->default(0.00);
                $table->boolean('block_on_overdue')->default(true);
                $table->decimal('max_unpaid_fines', 10, 2)->default(100.00);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['school_id', 'patron_group', 'material_type'], 'library_circ_policy_scope_unique');
                $table->index('school_id');
            });
        }

        if (! Schema::hasTable('library_fines')) {
            Schema::create('library_fines', function (Blueprint $table) use ($hasSchools): void {
                $table->id();
                if ($hasSchools) {
                    $table->foreignId('school_id')->nullable()->constrained('schools')->cascadeOnDelete();
                } else {
                    $table->unsignedBigInteger('school_id')->nullable();
                }
                $table->foreignId('borrow_record_id')->constrained('library_borrow_records')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('reason', 32)->default('overdue'); // overdue, lost, damaged, manual
                $table->decimal('amount', 10, 2);
                $table->decimal('amount_paid', 10, 2)->default(0.00);
                $table->string('status', 24)->default('unpaid')->index(); // unpaid, partial, paid, waived
                $table->foreignId('assessed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('assessed_at')->useCurrent();
                $table->foreignId('settled_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('settled_at')->nullable();
                $table->string('payment_reference', 120)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['user_id', 'status']);
                $table->index('school_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('library_fines');
        Schema::dropIfExists('library_circulation_policies');
    }
};
