<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_stocktaking_sessions')) {
            Schema::create('library_stocktaking_sessions', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('school_id')->nullable()->index();
                $table->string('name');
                $table->string('shelf_location')->nullable();
                $table->string('status', 24)->default('in_progress')->index();
                $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('started_at')->useCurrent();
                $table->timestamp('completed_at')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('library_stocktaking_scans')) {
            Schema::create('library_stocktaking_scans', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('session_id')->constrained('library_stocktaking_sessions')->cascadeOnDelete();
                $table->foreignId('book_copy_id')->nullable()->constrained('library_book_copies')->nullOnDelete();
                $table->string('scanned_code', 128);
                $table->string('result', 32)->default('matched');
                $table->foreignId('scanned_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('scanned_at')->useCurrent();
                $table->timestamps();

                $table->unique(['session_id', 'scanned_code'], 'library_stocktaking_session_code_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('library_stocktaking_scans');
        Schema::dropIfExists('library_stocktaking_sessions');
    }
};
