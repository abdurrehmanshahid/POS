<?php

namespace App\Services;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Reads the day's attendance from the HRMS, which is what talks to the
 * attendance machine. Read only.
 *
 * It signs in as an ordinary HRMS account that may view everyone's attendance
 * (the HR role), because the HRMS has no separate key for other systems.
 *
 * Anything unexpected throws. An empty or out-of-date answer looks exactly like
 * everybody being absent, so it must never be passed on as one.
 */
class HrmsAttendance
{
    public static function configured(): bool
    {
        return filled(config('services.hrms.url'))
            && filled(config('services.hrms.email'))
            && filled(config('services.hrms.password'));
    }

    /**
     * When each employee first checked in on $date, by upper-case employee
     * code; null for somebody who has not.
     *
     * @param  Carbon  $since  The machines must have been read at or after this.
     * @return array<string, Carbon|null>
     */
    public function firstCheckIns(string $date, Carbon $since, string $tz): array
    {
        $http = $this->signIn();

        // refresh=true has the HRMS read a machine it has not read for a while.
        $machines = $http->get('devices/health', ['refresh' => 'true'])->throw()->json();
        $this->assertFresh(is_array($machines) ? $machines : [], $since);

        $day = $http->get('attendance/day', ['on' => $date])->throw()->json();
        if (($day['day'] ?? null) !== $date || ! is_array($day['rows'] ?? null)) {
            throw new RuntimeException('The HRMS did not return the attendance for '.$date.'.');
        }

        $in = [];
        foreach ($day['rows'] as $row) {
            $code = mb_strtoupper(trim((string) ($row['employee']['code'] ?? '')));
            if ($code !== '') {
                // The HRMS gives local wall-clock time with no zone on it.
                $in[$code] = filled($row['first_in'] ?? null) ? Carbon::parse($row['first_in'], $tz) : null;
            }
        }

        return $in;
    }

    private function signIn(): PendingRequest
    {
        $response = $this->http()->post('auth/login', [
            'email' => config('services.hrms.email'),
            'password' => config('services.hrms.password'),
        ]);

        if ($response->json('status') === '2fa_required') {
            throw new RuntimeException('The HRMS asked for a 2FA code. The POS account there must be able to sign in with a password only.');
        }
        $token = $response->cookies()->getCookieByName('hrms_access')?->getValue();
        if (! $response->successful() || blank($token)) {
            throw new RuntimeException('Could not sign in to the HRMS (HTTP '.$response->status().'). Check HRMS_EMAIL and HRMS_PASSWORD.');
        }

        return $this->http()->withToken($token);
    }

    private function http(): PendingRequest
    {
        // A minute: the HRMS may be waking up, and reading a machine takes it up to 20 seconds.
        return Http::baseUrl(rtrim((string) config('services.hrms.url'), '/').'/api/v1')
            ->acceptJson()
            ->timeout(60);
    }

    /**
     * Refuse to go on unless every machine in use is working and, for one the
     * HRMS reads on a timer, has been read since the cut-off. A push machine
     * sends each check-in as it happens, so there is no read to date.
     *
     * @param  list<array<string, mixed>>  $machines
     */
    private function assertFresh(array $machines, Carbon $since): void
    {
        $active = array_filter($machines, fn ($m) => (bool) ($m['active'] ?? false));
        if ($active === []) {
            throw new RuntimeException('The HRMS has no attendance machine switched on.');
        }

        foreach ($active as $m) {
            $name = (string) ($m['name'] ?? 'Attendance machine');
            if (($m['last_status'] ?? null) !== 'ok') {
                throw new RuntimeException($name.' is not being read by the HRMS. Check it on the HRMS Devices page.');
            }
            if (($m['mode'] ?? null) === 'pull'
                && (blank($m['last_sync_at'] ?? null) || Carbon::parse($m['last_sync_at'])->lessThan($since))) {
                throw new RuntimeException($name.' has not been read since the cut-off yet.');
            }
        }
    }
}
