<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Lead;
use App\Models\LeadAttendance;
use App\Models\SuperAdmin;
use App\Models\User;
use App\Services\LeadAttendanceCheck;
use App\Services\LeadRotation;
use App\Support\Clock;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Livewire\Volt\Volt;
use Tests\TestCase;

class LeadAttendanceTest extends TestCase
{
    use RefreshDatabase;

    private User $sana;

    private User $ali;

    private User $eman;

    /** What the fake HRMS answers: first check-in by code, and its machine. */
    private array $in = [];

    private array $machine = [];

    private array $login = ['status' => 'ok'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        User::query()->update(['is_active' => false, 'receives_leads' => false]);

        // The standard shift, 10:00 to 20:00, every day.
        foreach (['sana' => 'BBT-1', 'ali' => 'BBT-2', 'eman' => 'BBT-3'] as $name => $code) {
            $this->{$name} = User::factory()->create(['name' => ucfirst($name), 'role_id' => 'officer', 'receives_leads' => true, 'hrms_code' => $code]);
        }

        config(['services.hrms.url' => 'https://hrms.test/', 'services.hrms.email' => 'pos@x.pk', 'services.hrms.password' => 'pw']);
        $this->in = ['BBT-1' => '09:55', 'BBT-2' => null, 'BBT-3' => '10:20'];
        $this->machine = ['name' => 'Front door', 'mode' => 'pull', 'active' => true, 'last_status' => 'ok', 'last_sync_at' => null];
        $this->at('12:00');

        Http::preventStrayRequests();
        Http::fake([
            'hrms.test/api/v1/auth/login' => fn () => Http::response($this->login, $this->login['status'] === 'ok' ? 200 : 401,
                $this->login['status'] === 'ok' ? ['Set-Cookie' => 'hrms_access=tok; Path=/; Secure; HttpOnly'] : []),
            'hrms.test/api/v1/devices/health*' => fn () => Http::response([$this->machine + []]),
            'hrms.test/api/v1/attendance/day*' => fn () => Http::response([
                'day' => LeadAttendance::today(),
                'rows' => collect($this->in)->map(fn ($t, $code) => [
                    'employee' => ['code' => $code], 'status' => $t ? 'present' : 'absent',
                    'first_in' => $t ? LeadAttendance::today().'T'.$t : null,
                ])->values()->all(),
            ]),
        ]);
    }

    /** Thursday 24 December 2026 at $time, the machine having just been read. */
    private function at(string $time): void
    {
        $this->travelTo(Carbon::parse('2026-12-24 '.$time, Clock::tz()));
        $this->machine['last_sync_at'] = now()->toIso8601String();
    }

    private function lead(string $name, User $to, string $stage = 'unread'): Lead
    {
        return Lead::create(['name' => $name, 'stage' => $stage, 'stage_changed_at' => now(), 'assigned_to' => $to->id]);
    }

    private function check(): void
    {
        $this->artisan('leads:check-attendance')->assertSuccessful();
    }

    private function assertNothingMoved(Lead $lead): void
    {
        $this->assertSame($this->ali->id, $lead->fresh()->assigned_to);
        $this->assertSame(0, LeadAttendance::count());
    }

    public function test_at_the_cutoff_only_the_uncontacted_leads_of_the_missing_are_shared_out(): void
    {
        $new = collect(range(1, 4))->map(fn ($i) => $this->lead("New $i", $this->ali));
        $talking = $this->lead('Talking', $this->ali, 'contacted');
        $interested = $this->lead('Interested', $this->ali, 'interested');
        $sanas = $this->lead('Hers', $this->sana);

        $this->check();

        $this->assertSame([2, 2], [
            Lead::whereIn('id', $new->pluck('id'))->where('assigned_to', $this->sana->id)->count(),
            Lead::whereIn('id', $new->pluck('id'))->where('assigned_to', $this->eman->id)->count(),
        ]);
        $this->assertSame($this->ali->id, $talking->fresh()->assigned_to);
        $this->assertSame($this->ali->id, $interested->fresh()->assigned_to);
        $this->assertSame($this->sana->id, $sanas->fresh()->assigned_to);

        $row = LeadAttendance::where('user_id', $this->ali->id)->firstOrFail();
        $this->assertSame(['missing', null, 4], [$row->status, $row->checked_in_at, $row->leads_moved]);
        $this->assertSame('09:55', LeadAttendance::where('user_id', $this->sana->id)->firstOrFail()->checked_in_at);
        $this->assertSame(1, AuditLog::where('action', 'Absent at 12:00, leads shared out')->count());
        Http::assertSent(fn ($r) => str_contains($r->url(), 'attendance/day') && $r->hasHeader('Authorization', 'Bearer tok'));
    }

    public function test_somebody_who_comes_in_late_gets_nothing_more_that_day_and_is_back_the_next(): void
    {
        // The HRMS could not be read until 12:20, by when Ali had come in at 12:01.
        $this->in['BBT-2'] = '12:01';
        $lead = $this->lead('New', $this->ali);
        $this->at('12:20');
        $this->check();

        $this->assertNotSame($this->ali->id, $lead->fresh()->assigned_to);
        $this->assertSame('missing', LeadAttendance::where('user_id', $this->ali->id)->firstOrFail()->status);

        $given = fn () => collect(range(1, 6))->map(fn () => app(LeadRotation::class)->forNewLead()['assigned_to']);
        $this->at('17:00');
        $this->assertNotContains($this->ali->id, $given());

        $this->travelTo(Carbon::parse('2026-12-25 10:30', Clock::tz()));
        $this->assertContains($this->ali->id, $given());
    }

    public function test_a_check_in_exactly_at_the_cutoff_is_on_time(): void
    {
        $this->in['BBT-2'] = '12:00';
        $lead = $this->lead('New', $this->ali);
        $this->check();

        $this->assertSame($this->ali->id, $lead->fresh()->assigned_to);
        $this->assertSame('present', LeadAttendance::where('user_id', $this->ali->id)->firstOrFail()->status);
    }

    public function test_it_waits_for_the_cutoff_and_runs_once_a_day(): void
    {
        $lead = $this->lead('New', $this->ali);
        $this->at('11:59');
        $this->check();
        $this->assertNothingMoved($lead);

        $this->at('12:00');
        $this->check();
        $this->assertSame(3, LeadAttendance::count());

        // Given back to Ali by hand afterwards, it stays with him.
        $lead->fresh()->update(['assigned_to' => $this->ali->id]);
        $this->at('12:05');
        $this->assertFalse(LeadAttendanceCheck::due());
        $this->check();
        $this->assertSame($this->ali->id, $lead->fresh()->assigned_to);
    }

    public function test_nothing_moves_while_the_hrms_cannot_be_relied_on(): void
    {
        $lead = $this->lead('New', $this->ali);

        $this->machine['last_sync_at'] = now()->subMinutes(3)->toIso8601String();
        $this->artisan('leads:check-attendance')->assertFailed();
        $this->assertNothingMoved($lead);

        $this->at('12:05');
        $this->machine['last_status'] = 'error';
        $this->artisan('leads:check-attendance')->assertFailed();
        $this->assertNothingMoved($lead);

        $this->machine = ['active' => false] + $this->machine;
        $this->artisan('leads:check-attendance')->assertFailed();
        $this->assertNothingMoved($lead);

        $this->login = ['status' => 'no'];
        $this->artisan('leads:check-attendance')->assertFailed();
        $this->assertNothingMoved($lead);
        $this->assertFalse(LeadAttendanceCheck::last()['ok']);

        // Back again: the next run does the work.
        $this->login = ['status' => 'ok'];
        $this->machine = ['active' => true, 'last_status' => 'ok'] + $this->machine;
        $this->check();
        $this->assertNotSame($this->ali->id, $lead->fresh()->assigned_to);
    }

    public function test_nothing_moves_on_a_day_nobody_came_in(): void
    {
        $lead = $this->lead('New', $this->ali);
        $this->in = ['BBT-1' => null, 'BBT-2' => null, 'BBT-3' => null];
        $this->check();
        $this->assertNothingMoved($lead);
    }

    public function test_leads_stay_put_when_nobody_is_here_to_take_them(): void
    {
        $lead = $this->lead('New', $this->ali);
        // Somebody outside the leads team is in, but none of the team is.
        $this->in = ['BBT-1' => null, 'BBT-2' => null, 'BBT-3' => null, 'BBT-9' => '09:00'];
        $this->check();
        $this->assertNothingMoved($lead);
    }

    public function test_people_not_linked_unknown_or_on_a_later_shift_are_left_alone(): void
    {
        $this->sana->forceFill(['hrms_code' => null])->save();
        $this->eman->forceFill(['hrms_code' => 'BBT-99'])->save();
        $this->ali->forceFill(['shift_start' => '14:00', 'shift_end' => '22:00'])->save();
        $leads = collect([$this->sana, $this->eman, $this->ali])->map(fn ($u) => $this->lead('For '.$u->name, $u));
        $this->in['BBT-1'] = '09:00';

        $this->check();

        $this->assertSame([$this->sana->id, $this->eman->id, $this->ali->id], $leads->map(fn ($l) => $l->fresh()->assigned_to)->all());
        $this->assertSame(0, LeadAttendance::count());
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $lead = $this->lead('New', $this->ali);
        $this->at('11:00');
        $this->artisan('leads:check-attendance --dry-run')->assertSuccessful()->expectsOutputToContain('would be shared out');
        $this->assertNothingMoved($lead);
        $this->assertNull(LeadAttendanceCheck::last());
    }

    public function test_the_super_admin_links_people_and_sees_who_was_in(): void
    {
        $this->get('/superadmin/attendance')->assertRedirect();

        $this->lead('New', $this->ali);
        $this->check();
        Auth::guard('superadmin')->login(SuperAdmin::create(['name' => 'Owner', 'username' => 'owner', 'email' => 'o@x.pk', 'password' => 'secret-pass', 'is_active' => true]));
        $this->get('/superadmin/attendance')->assertOk();

        Volt::test('superadmin.attendance')
            ->assertSeeInOrder(['Ali', 'Not in by 12:00', 'Eman', 'In on time', 'Sana'])
            ->call('setCode', $this->ali->id, 'bbt-1')
            ->call('setCode', $this->sana->id, ' bbt-7 ')
            ->set('date', '2026-12-23')
            ->assertDontSee('Not in by 12:00');

        $this->assertSame('BBT-2', $this->ali->fresh()->hrms_code, 'BBT-1 is already Sana');
        $this->assertSame('BBT-7', $this->sana->fresh()->hrms_code);

        Volt::test('superadmin.leads')->assertSee('No leads today');
    }
}
