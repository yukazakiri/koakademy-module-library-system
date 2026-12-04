<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('library_book_holds')) {
            return;
        }

        Schema::create('library_book_holds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('school_id')->nullable()->index();
            $table->foreignId('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignId('book_copy_id')->nullable()->constrained('library_book_copies')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('status', 24)->default('queued')->index();
            $table->unsignedInteger('queue_position')->default(1);
            $table->timestamp('placed_at')->useCurrent();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('fulfilled_borrow_record_id')->nullable()->constrained('library_borrow_records')->nullOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('notified_ready_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['book_id', 'status', 'placed_at'], 'library_holds_book_queue_idx');
            $table->index(['user_id', 'status'], 'library_holds_user_status_idx');
            $table->index(['status', 'expires_at'], 'library_holds_status_expires_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_book_holds');
    }
};
