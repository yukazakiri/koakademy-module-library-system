<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_reading_lists')) {
            Schema::create('library_reading_lists', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('school_id')->nullable()->index();
                $table->string('title');
                $table->unsignedBigInteger('course_id')->nullable()->index();
                $table->unsignedBigInteger('subject_id')->nullable()->index();
                $table->unsignedBigInteger('faculty_id')->nullable()->index();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('academic_term', 80)->nullable();
                $table->text('description')->nullable();
                $table->boolean('is_published')->default(true)->index();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('library_reading_list_items')) {
            Schema::create('library_reading_list_items', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('reading_list_id')->constrained('library_reading_lists')->cascadeOnDelete();
                $table->foreignId('book_id')->constrained('library_books')->cascadeOnDelete();
                $table->string('requirement', 24)->default('required');
                $table->unsignedInteger('position')->default(1);
                $table->text('faculty_notes')->nullable();
                $table->timestamps();

                $table->unique(['reading_list_id', 'book_id'], 'library_reading_list_book_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('library_reading_list_items');
        Schema::dropIfExists('library_reading_lists');
    }
};
