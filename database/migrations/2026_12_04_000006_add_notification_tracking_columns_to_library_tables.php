<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('library_borrow_records')) {
            Schema::table('library_borrow_records', function (Blueprint $table): void {
                if (! Schema::hasColumn('library_borrow_records', 'due_soon_notified_at')) {
                    $table->timestamp('due_soon_notified_at')->nullable()->after('returned_by');
                }
                if (! Schema::hasColumn('library_borrow_records', 'last_overdue_notified_at')) {
                    $table->timestamp('last_overdue_notified_at')->nullable()->after('due_soon_notified_at');
                }
            });
        }

        if (Schema::hasTable('library_book_digital_editions')) {
            Schema::table('library_book_digital_editions', function (Blueprint $table): void {
                if (! Schema::hasColumn('library_book_digital_editions', 'expiry_notified_at')) {
                    $table->timestamp('expiry_notified_at')->nullable()->after('rights_expires_at');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('library_borrow_records')) {
            Schema::table('library_borrow_records', function (Blueprint $table): void {
                foreach (['due_soon_notified_at', 'last_overdue_notified_at'] as $col) {
                    if (Schema::hasColumn('library_borrow_records', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        if (Schema::hasTable('library_book_digital_editions')) {
            Schema::table('library_book_digital_editions', function (Blueprint $table): void {
                if (Schema::hasColumn('library_book_digital_editions', 'expiry_notified_at')) {
                    $table->dropColumn('expiry_notified_at');
                }
            });
        }
    }
};
