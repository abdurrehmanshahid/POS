<?php

namespace App\Console\Commands;

use App\Services\HrmsAttendance;
use App\Services\LeadAttendanceCheck;
use Illuminate\Console\Command;
use Throwable;

/**
 * Take the uncontacted leads off anybody who had not checked in by the cut-off.
 * See App\Services\LeadAttendanceCheck. Scheduled every five minutes; it does
 * something once a day, on the first run after the cut-off that gets a reliable
 * answer from the HRMS.
 */
class CheckLeadAttendance extends Command
{
    protected $signature = 'leads:check-attendance
        {--dry-run : Show who is in and what would move, at any time of day, and change nothing}';

    protected $description = 'Share out the uncontacted leads of anybody absent at the cut-off';

    public function handle(LeadAttendanceCheck $check): int
    {
        if (! HrmsAttendance::configured()) {
            $this->error('HRMS_URL, HRMS_EMAIL and HRMS_PASSWORD must all be set in .env.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! LeadAttendanceCheck::due()) {
            $this->line('Nothing to do: it is outside the check hours, or today is already settled.');

            return self::SUCCESS;
        }

        try {
            $result = $check->run($dryRun);
        } catch (Throwable $e) {
            $this->error('Attendance check failed, no leads moved: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Name', 'Status', 'Checked in', 'Leads'], array_map(
            fn ($p) => [$p['user']->name, $p['status'], $p['in'] ?? '-', $p['leads']], $result['people']));
        $this->info($result['message']);

        return self::SUCCESS;
    }
}
