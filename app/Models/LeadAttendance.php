<?php

namespace App\Models;

use App\Support\Clock;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

/**
 * Whether somebody who gets leads had checked in by the cut-off, for one day.
 * Written only by App\Services\LeadAttendanceCheck.
 *
 * `date` is left as a plain "Y-m-d" string: it is a day on the institute's
 * clock, not an instant.
 */
class LeadAttendance extends Model
{
    public const PRESENT = 'present';

    public const MISSING = 'missing';

    protected $fillable = ['user_id', 'date', 'status', 'checked_in_at', 'leads_moved'];

    protected $casts = ['leads_moved' => 'integer'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class)->withTrashed();
    }

    /** Today, on the institute's clock. */
    public static function today(): string
    {
        return Clock::now()->toDateString();
    }

    /** @return Collection<int, int> Ids of everybody out of the rotation for the rest of today. */
    public static function missingToday(): Collection
    {
        return static::query()->where('date', self::today())->where('status', self::MISSING)
            ->pluck('user_id')->map(fn ($id) => (int) $id);
    }
}
