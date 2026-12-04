<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('library_study_notes')) {
            return;
        }

        Schema::create('library_study_notes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('school_id')->nullable()->index();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->unsignedInteger('page');
            $table->text('selected_text')->nullable();
            $table->text('note');
            $table->string('color', 20)->default('amber');
            $table->timestamps();

            $table->index(['user_id', 'book_id', 'page'], 'library_study_notes_user_book_page_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_study_notes');
    }
};
