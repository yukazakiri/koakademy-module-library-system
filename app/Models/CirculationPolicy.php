<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

final class CirculationPolicy extends Model
{
    use BelongsToSchool;

    public const array PATRON_GROUPS = [
        'default' => 'All Patrons (Default)',
        'student' => 'College / Undergraduate Student',
        'shs_student' => 'Senior High School Student',
        'graduate_student' => 'Graduate Student',
        'faculty' => 'Faculty Member',
        'staff' => 'Administrative & Support Staff',
    ];

    protected $table = 'library_circulation_policies';

    protected $fillable = [
        'school_id',
        'patron_group',
        'material_type',
        'max_active_loans',
        'loan_days',
        'max_renewals',
        'renewal_days',
        'grace_period_days',
        'daily_fine_rate',
        'max_fine_amount',
        'lost_item_fee',
        'block_on_overdue',
        'max_unpaid_fines',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'max_active_loans' => 'integer',
            'loan_days' => 'integer',
            'max_renewals' => 'integer',
            'renewal_days' => 'integer',
            'grace_period_days' => 'integer',
            'daily_fine_rate' => 'decimal:2',
            'max_fine_amount' => 'decimal:2',
            'lost_item_fee' => 'decimal:2',
            'block_on_overdue' => 'boolean',
            'max_unpaid_fines' => 'decimal:2',
            'is_active' => 'boolean',
        ];
    }

    /**
     * Built-in sensible defaults per patron group when no custom DB policy is configured.
     *
     * @return array<string, mixed>
     */
    public static function defaultsForPatronGroup(string $patronGroup): array
    {
        return match ($patronGroup) {
            'faculty' => [
                'patron_group' => 'faculty',
                'material_type' => 'default',
                'max_active_loans' => 10,
                'loan_days' => 14,
                'max_renewals' => 2,
                'renewal_days' => 14,
                'grace_period_days' => 2,
                'daily_fine_rate' => 5.00,
                'max_fine_amount' => 500.00,
                'lost_item_fee' => 0.00,
                'block_on_overdue' => true,
                'max_unpaid_fines' => 200.00,
                'is_active' => true,
            ],
            'graduate_student' => [
                'patron_group' => 'graduate_student',
                'material_type' => 'default',
                'max_active_loans' => 5,
                'loan_days' => 14,
                'max_renewals' => 2,
                'renewal_days' => 7,
                'grace_period_days' => 1,
                'daily_fine_rate' => 5.00,
                'max_fine_amount' => 500.00,
                'lost_item_fee' => 0.00,
                'block_on_overdue' => true,
                'max_unpaid_fines' => 150.00,
                'is_active' => true,
            ],
            'shs_student' => [
                'patron_group' => 'shs_student',
                'material_type' => 'default',
                'max_active_loans' => 2,
                'loan_days' => 5,
                'max_renewals' => 1,
                'renewal_days' => 5,
                'grace_period_days' => 0,
                'daily_fine_rate' => 5.00,
                'max_fine_amount' => 300.00,
                'lost_item_fee' => 0.00,
                'block_on_overdue' => true,
                'max_unpaid_fines' => 100.00,
                'is_active' => true,
            ],
            'staff' => [
                'patron_group' => 'staff',
                'material_type' => 'default',
                'max_active_loans' => 5,
                'loan_days' => 10,
                'max_renewals' => 1,
                'renewal_days' => 7,
                'grace_period_days' => 1,
                'daily_fine_rate' => 5.00,
                'max_fine_amount' => 500.00,
                'lost_item_fee' => 0.00,
                'block_on_overdue' => true,
                'max_unpaid_fines' => 150.00,
                'is_active' => true,
            ],
            default => [
                'patron_group' => $patronGroup,
                'material_type' => 'default',
                'max_active_loans' => 3,
                'loan_days' => 7,
                'max_renewals' => 1,
                'renewal_days' => 7,
                'grace_period_days' => 0,
                'daily_fine_rate' => 5.00,
                'max_fine_amount' => 500.00,
                'lost_item_fee' => 0.00,
                'block_on_overdue' => true,
                'max_unpaid_fines' => 100.00,
                'is_active' => true,
            ],
        };
    }
}
