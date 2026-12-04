<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array TABLES = [
        'library_authors',
        'library_categories',
        'library_books',
        'library_borrow_records',
    ];

    public function up(): void
    {
        $hasSchoolsTable = Schema::hasTable('schools');

        foreach (self::TABLES as $tableName) {
            if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'school_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($hasSchoolsTable): void {
                if ($hasSchoolsTable) {
                    $table->foreignId('school_id')->nullable()->after('id')->constrained('schools')->cascadeOnDelete();
                } else {
                    $table->unsignedBigInteger('school_id')->nullable()->after('id');
                }

                $table->index('school_id');
            });
        }
    }

    public function down(): void
    {
        $hasSchoolsTable = Schema::hasTable('schools');

        foreach (array_reverse(self::TABLES) as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'school_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($hasSchoolsTable): void {
                if ($hasSchoolsTable) {
                    $table->dropForeign(['school_id']);
                }

                $table->dropIndex(['school_id']);
                $table->dropColumn('school_id');
            });
        }
    }
};
