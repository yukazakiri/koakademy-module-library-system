<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('library_research_papers')) {
            Schema::table('library_research_papers', function (Blueprint $table): void {
                if (! Schema::hasColumn('library_research_papers', 'extracted_text')) {
                    $table->longText('extracted_text')->nullable()->after('notes');
                }
                if (! Schema::hasColumn('library_research_papers', 'text_fingerprint_sha256')) {
                    $table->string('text_fingerprint_sha256', 64)->nullable()->index()->after('extracted_text');
                }
            });
        }

        if (! Schema::hasTable('library_research_integrity_reports')) {
            Schema::create('library_research_integrity_reports', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('school_id')->nullable()->index();
                $table->foreignId('research_paper_id')->constrained('library_research_papers')->cascadeOnDelete();
                $table->string('status', 24)->default('pending')->index();
                $table->string('provider', 32)->default('builtin');
                $table->decimal('overall_similarity_percent', 5, 2)->default(0);
                $table->decimal('campus_similarity_percent', 5, 2)->default(0);
                $table->decimal('external_similarity_percent', 5, 2)->nullable();
                $table->unsignedInteger('word_count')->default(0);
                $table->unsignedInteger('total_references_found')->default(0);
                $table->unsignedInteger('verified_references_count')->default(0);
                $table->unsignedInteger('unverified_references_count')->default(0);
                $table->unsignedInteger('retracted_references_count')->default(0);
                $table->json('campus_matches')->nullable();
                $table->json('external_matches')->nullable();
                $table->json('citations_report')->nullable();
                $table->json('related_literature')->nullable();
                $table->string('external_scan_id', 128)->nullable()->index();
                $table->text('error_message')->nullable();
                $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('scanned_at')->nullable();
                $table->timestamps();

                $table->index(['research_paper_id', 'created_at'], 'library_integrity_paper_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('library_research_integrity_reports');

        if (Schema::hasTable('library_research_papers')) {
            Schema::table('library_research_papers', function (Blueprint $table): void {
                foreach (['text_fingerprint_sha256', 'extracted_text'] as $column) {
                    if (Schema::hasColumn('library_research_papers', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
