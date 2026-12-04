<?php

declare(strict_types=1);

namespace Modules\LibrarySystem\Models;

use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class StocktakingSession extends Model
{
    use BelongsToSchool;

    protected $table = 'library_stocktaking_sessions';

    protected $fillable = [
        'school_id',
        'name',
        'shelf_location',
        'status',
        'started_by',
        'completed_by',
        'started_at',
        'completed_at',
        'notes',
    ];

    protected $attributes = [
        'status' => 'in_progress',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function scans(): HasMany
    {
        return $this->hasMany(StocktakingScan::class, 'session_id');
    }

    public function startedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'started_by');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
