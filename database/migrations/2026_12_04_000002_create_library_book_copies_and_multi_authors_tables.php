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

        if (Schema::hasTable('library_books') && ! Schema::hasColumn('library_books', 'material_type')) {
            Schema::table('library_books', function (Blueprint $table): void {
                $table->string('material_type', 32)->default('general')->after('format')->index();
            });
        }

        if (! Schema::hasTable('library_book_copies')) {
            Schema::create('library_book_copies', function (Blueprint $table) use ($hasSchools): void {
                $table->id();
                if ($hasSchools) {
                    $table->foreignId('school_id')->nullable()->constrained('schools')->cascadeOnDelete();
                } else {
                    $table->unsignedBigInteger('school_id')->nullable();
                }
                $table->foreignId('book_id')->constrained('library_books')->cascadeOnDelete();
                $table->string('accession_number', 100)->index();
                $table->string('barcode', 100)->nullable()->unique();
                $table->string('call_number', 255)->nullable();
                $table->string('shelf_location', 255)->nullable();
                $table->string('material_type', 32)->default('general')->index();
                $table->string('status', 32)->default('available')->index();
                $table->string('condition', 32)->default('good');
                $table->string('acquisition_source', 255)->nullable();
                $table->date('acquisition_date')->nullable();
                $table->decimal('replacement_cost', 10, 2)->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
                $table->softDeletes();

                $table->index(['book_id', 'status']);
                $table->index('school_id');
            });
        }

        if (! Schema::hasTable('library_author_book')) {
            Schema::create('library_author_book', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('book_id')->constrained('library_books')->cascadeOnDelete();
                $table->foreignId('author_id')->constrained('library_authors')->cascadeOnDelete();
                $table->string('role', 32)->default('author');
                $table->unsignedSmallInteger('position')->default(0);
                $table->timestamps();

                $table->unique(['book_id', 'author_id', 'role'], 'library_author_book_unique');
            });
        }

        if (Schema::hasTable('library_borrow_records')) {
            Schema::table('library_borrow_records', function (Blueprint $table): void {
                if (! Schema::hasColumn('library_borrow_records', 'book_copy_id')) {
                    $table->foreignId('book_copy_id')
                        ->nullable()
                        ->after('book_id')
                        ->constrained('library_book_copies')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn('library_borrow_records', 'renewals_count')) {
                    $table->unsignedTinyInteger('renewals_count')->default(0)->after('status');
                }

                if (! Schema::hasColumn('library_borrow_records', 'checked_out_by')) {
                    $table->foreignId('checked_out_by')
                        ->nullable()
                        ->after('notes')
                        ->constrained('users')
                        ->nullOnDelete();
                }

                if (! Schema::hasColumn('library_borrow_records', 'returned_by')) {
                    $table->foreignId('returned_by')
                        ->nullable()
                        ->after('checked_out_by')
                        ->constrained('users')
                        ->nullOnDelete();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('library_borrow_records')) {
            Schema::table('library_borrow_records', function (Blueprint $table): void {
                foreach (['returned_by', 'checked_out_by', 'book_copy_id'] as $column) {
                    if (Schema::hasColumn('library_borrow_records', $column)) {
                        $table->dropConstrainedForeignId($column);
                    }
                }
                if (Schema::hasColumn('library_borrow_records', 'renewals_count')) {
                    $table->dropColumn('renewals_count');
                }
            });
        }

        Schema::dropIfExists('library_author_book');
        Schema::dropIfExists('library_book_copies');

        if (Schema::hasTable('library_books') && Schema::hasColumn('library_books', 'material_type')) {
            Schema::table('library_books', function (Blueprint $table): void {
                $table->dropIndex(['material_type']);
                $table->dropColumn('material_type');
            });
        }
    }
};
