<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_research_papers')) {
            return;
        }

        Schema::table('library_research_papers', function (Blueprint $table): void {
            if (! Schema::hasColumn('library_research_papers', 'submitted_by_user_id')) {
                $table->foreignId('submitted_by_user_id')
                    ->nullable()
                    ->after('student_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('library_research_papers', 'review_status')) {
                $table->string('review_status', 32)
                    ->default('approved')
                    ->after('status')
                    ->index();
            }

            if (! Schema::hasColumn('library_research_papers', 'reviewed_by')) {
                $table->foreignId('reviewed_by')
                    ->nullable()
                    ->after('review_status')
                    ->constrained('users')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('library_research_papers', 'reviewed_at')) {
                $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            }

            if (! Schema::hasColumn('library_research_papers', 'review_notes')) {
                $table->text('review_notes')->nullable()->after('reviewed_at');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('library_research_papers')) {
            return;
        }

        Schema::table('library_research_papers', function (Blueprint $table): void {
            foreach (['review_notes', 'reviewed_at', 'review_status'] as $column) {
                if (Schema::hasColumn('library_research_papers', $column)) {
                    $table->dropColumn($column);
                }
            }
            if (Schema::hasColumn('library_research_papers', 'reviewed_by')) {
                $table->dropConstrainedForeignId('reviewed_by');
            }
            if (Schema::hasColumn('library_research_papers', 'submitted_by_user_id')) {
                $table->dropConstrainedForeignId('submitted_by_user_id');
            }
        });
    }
};
