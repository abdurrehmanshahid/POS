<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadAttendance;
use App\Models\User;
use App\Support\Clock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Once a day, at the cut-off (12:00), take the uncontacted leads off anybody
 * who has not checked in and share them out among those who have.
 *
 * Missing at the cut-off means missing for the day: somebody who comes in later
 * gets nothing back and no new leads until tomorrow (LeadRotation::onShift()).
 * Leave and days off count as missing, since nobody is working those leads.
 * Leads already contacted stay with whoever is talking to them.
 *
 * Not checked, and so left alone:
 *  - anybody with no HRMS code, or a code the HRMS does not know;
 *  - anybody whose shift today starts at the cut-off or later.
 *
 * Nothing at all happens while the HRMS or the machine cannot be relied on, or
 * nobody in the whole company has checked in (a holiday, or a machine that is
 * down), or nobody is left to take the leads. The next run tries again.
 */
class LeadAttendanceCheck
{
    private const LAST_KEY = 'leads.attendance.last';

    public function __construct(private HrmsAttendance $hrms, private LeadRotation $rotation) {}

    /** Today's cut-off, on the institute's clock. */
    public static function cutoff(): Carbon
    {
        [$h, $m] = array_map('intval', explode(':', self::cutoffLabel()));

        return Clock::now()->startOfDay()->setTime($h, $m);
    }

    /** "12:00" */
    public static function cutoffLabel(): string
    {
        $time = (string) config('services.hrms.cutoff');

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) ? $time : '12:00';
    }

    /**
     * Whether to look now: the cut-off has passed within the last three hours
     * and today is not settled. After that it is too late to be worth it.
     */
    public static function due(): bool
    {
        $now = Clock::now();
        $cutoff = self::cutoff();

        return $now->greaterThanOrEqualTo($cutoff)
            && $now->lessThan($cutoff->copy()->addHours(3))
            && ! LeadAttendance::where('date', LeadAttendance::today())->exists();
    }

    /** @return array{at: string, ok: bool, message: string}|null How the last run went. */
    public static function last(): ?array
    {
        return Cache::get(self::LAST_KEY);
    }

    /**
     * Run the check. With $dryRun, work out the same answer at any time of day
     * and change nothing.
     *
     * @return array{done: bool, message: string, people: list<array{user: User, status: string, in: string|null, leads: int}>}
     */
    public function run(bool $dryRun = false): array
    {
        try {
            $result = $this->check($dryRun);
        } catch (Throwable $e) {
            if (! $dryRun) {
                $this->remember(false, $e->getMessage());
            }
            throw $e;
        }

        if (! $dryRun) {
            $this->remember($result['done'], $result['message']);
        }

        return $result;
    }

    private function check(bool $dryRun): array
    {
        $cutoff = self::cutoff();
        $since = $dryRun && Clock::now()->lessThan($cutoff) ? Clock::now()->startOfDay() : $cutoff;
        $checkIns = $this->hrms->firstCheckIns(LeadAttendance::today(), $since, Clock::tz());
        $inTime = fn (?Carbon $at) => $at !== null && $at->lessThanOrEqualTo($cutoff);

        $people = $this->rotation->members()
            ->map(function (User $user) use ($checkIns, $inTime, $cutoff) {
                $code = mb_strtoupper(trim((string) $user->hrms_code));
                $in = $checkIns[$code] ?? null;
                $status = match (true) {
                    $code === '' => 'not linked',
                    ! array_key_exists($code, $checkIns) => 'code not in HRMS',
                    $this->startsLater($user, $cutoff) => 'shift starts later',
                    $inTime($in) => LeadAttendance::PRESENT,
                    default => LeadAttendance::MISSING,
                };

                return [
                    'user' => $user, 'status' => $status, 'in' => $in?->format('H:i'),
                    'leads' => $status === LeadAttendance::MISSING ? $this->uncontacted($user) : 0,
                ];
            });

        $answer = fn (bool $done, string $message) => ['done' => $done, 'message' => $message, 'people' => $people->values()->all()];

        if (! collect($checkIns)->contains($inTime)) {
            return $answer(false, 'Nobody in the company has checked in today, so no leads were moved.');
        }

        $checked = $people->whereIn('status', [LeadAttendance::PRESENT, LeadAttendance::MISSING]);
        if ($checked->isEmpty()) {
            return $answer(false, 'Nobody who gets leads is linked to the HRMS, so nobody was checked.');
        }

        $missing = $checked->where('status', LeadAttendance::MISSING);
        $takers = $this->rotation->onShift()->whereNotIn('id', $missing->pluck('user.id'));
        if ($missing->isNotEmpty() && $takers->isEmpty()) {
            return $answer(false, 'Nobody is here to take the leads, so they were left where they are.');
        }

        if (! $dryRun) {
            $people = $this->settle($people, $checked, $missing);
        }

        return $answer(true, $missing->isEmpty()
            ? 'Everyone checked had come in on time.'
            : $missing->map(fn ($p) => $p['user']->name)->implode(', ').' not in by '.self::cutoffLabel().'; '
                .$people->sum('leads').' uncontacted leads '.($dryRun ? 'would be shared out.' : 'shared out.'));
    }

    /** Write the day down, then move the leads. All of it or none of it. */
    private function settle(Collection $people, Collection $checked, Collection $missing): Collection
    {
        return DB::transaction(function () use ($people, $checked, $missing) {
            // Everybody first, so no lead goes from one missing person to another.
            foreach ($checked as $p) {
                LeadAttendance::create([
                    'user_id' => $p['user']->id, 'date' => LeadAttendance::today(),
                    'status' => $p['status'], 'checked_in_at' => $p['in'],
                ]);
            }

            foreach ($missing as $i => $p) {
                $given = $this->rotation->handOver($p['user'], uncontactedOnly: true);
                $p['leads'] = array_sum($given);
                $people[$i] = $p;
                LeadAttendance::where('user_id', $p['user']->id)->where('date', LeadAttendance::today())
                    ->update(['leads_moved' => $p['leads']]);

                Audit::record('Absent at '.self::cutoffLabel().', leads shared out', null, [
                    'subject' => $p['user'],
                    'subject_label' => $p['user']->username.' · '.$p['user']->name,
                    'field' => 'assigned_to',
                    'context' => ['checked_in_at' => $p['in'], 'leads' => $p['leads'], 'given' => $given],
                ]);
            }

            return $people;
        });
    }

    /** Whether their shift today begins at the cut-off or after it, so they are not expected yet. */
    private function startsLater(User $user, Carbon $cutoff): bool
    {
        return $user->shift_start !== $user->shift_end
            && str_contains((string) $user->shift_days, (string) $cutoff->dayOfWeekIso)
            && $user->shift_start >= $cutoff->format('H:i');
    }

    private function uncontacted(User $user): int
    {
        return Lead::where('stage', 'unread')->where('assigned_to', $user->id)->count();
    }

    private function remember(bool $ok, string $message): void
    {
        Cache::forever(self::LAST_KEY, ['at' => now()->toIso8601String(), 'ok' => $ok, 'message' => $message]);
    }
}
