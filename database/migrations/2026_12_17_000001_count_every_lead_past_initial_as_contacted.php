<?php

use App\Services\LeadContactTimes;
use App\Support\Clock;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Note as contacted every lead that has left Initial (Unread) without it.
 *
 * Until now only a move to Contacted noted who contacted a lead and when, so a
 * lead called and moved straight to Not interested, Interested and so on was
 * never counted as contacted. From now on any move out of Initial notes it
 * (see Lead::booted); this catches up the leads moved before that.
 *
 * Who moved them was not recorded, so each is noted against the person it is
 * assigned to (or who added it), at the time it last changed stage. For a lead
 * moved once, straight out of Initial, that is exactly when it was contacted.
 * Those people's averages for the days concerned are then worked out again.
 *
 * Not undone on rollback: the leads were contacted, and which of them were
 * noted here rather than by a person is not kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        $missing = DB::table('leads')
            ->where('stage', '!=', 'unread')
            ->whereNull('contacted_at');

        $ids = (clone $missing)->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }

        $ids->chunk(500)->each(fn ($chunk) => DB::table('leads')->whereIn('id', $chunk->all())->update([
            'contacted_at' => DB::raw('COALESCE(stage_changed_at, updated_at, created_at)'),
            'contacted_by' => DB::raw('COALESCE(contacted_by, assigned_to, created_by)'),
        ]));

        $times = app(LeadContactTimes::class);
        $ids->chunk(500)->each(function ($chunk) use ($times) {
            DB::table('leads')->whereIn('id', $chunk->all())->whereNotNull('contacted_by')
                ->get(['contacted_by', 'contacted_at'])
                ->map(fn ($l) => [(int) $l->contacted_by, Clock::local(Carbon::parse($l->contacted_at, 'UTC'))->format('Y-m-d')])
                ->unique(fn ($p) => $p[0].'|'.$p[1])
                ->each(fn ($p) => $times->record($p[0], $p[1]));
        });
    }

    public function down(): void
    {
        // Left as noted; see above.
    }
};
