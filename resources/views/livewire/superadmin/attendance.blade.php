<?php

use App\Models\LeadAttendance;
use App\Models\User;
use App\Services\Audit;
use App\Services\HrmsAttendance;
use App\Services\LeadAttendanceCheck;
use App\Services\LeadRotation;
use App\Support\Clock;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Layout;
use Livewire\Volt\Component;

/**
 * The daily attendance check on the people who get leads: which HRMS employee
 * each one is, and for any day, who was in by the cut-off and how many leads
 * were taken off those who were not. See App\Services\LeadAttendanceCheck.
 */
new #[Layout('components.layouts.super')] class extends Component {
    /** The day shown, "Y-m-d" on the institute's clock. */
    public string $date = '';

    public function mount(): void
    {
        $this->date = LeadAttendance::today();
    }

    /** Link somebody to their HRMS employee code, or unlink them with an empty one. */
    public function setCode(int $id, string $value): void
    {
        $u = User::findOrFail($id);
        $new = mb_strtoupper(trim($value)) ?: null;
        $old = $u->hrms_code;
        if ($new === $old) {
            return;
        }
        if ($new !== null && mb_strlen($new) > 20) {
            $this->dispatch('bbt-toast', tone: 'warn', title: $u->name, msg: 'That code is too long.');

            return;
        }
        // Two people on one code would both be judged by one person's check-in.
        $taken = $new ? User::where('hrms_code', $new)->whereKeyNot($u->id)->first() : null;
        if ($taken) {
            $this->dispatch('bbt-toast', tone: 'warn', title: $u->name, msg: $new.' is already '.$taken->name.'.');

            return;
        }

        $u->forceFill(['hrms_code' => $new])->save();
        Audit::record('HRMS code changed', auth()->guard('superadmin')->user(), [
            'subject' => $u,
            'subject_label' => $u->username.' · '.$u->name,
            'field' => 'hrms_code',
            'old_value' => $old,
            'new_value' => $new,
        ]);

        $this->dispatch('bbt-toast', tone: 'ok', title: $u->name,
            msg: $new ? 'Linked to '.$new.' in the HRMS.' : 'No longer checked for attendance.');
    }

    public function with(LeadRotation $rotation): array
    {
        $date = Carbon::hasFormat($this->date, 'Y-m-d') ? $this->date : LeadAttendance::today();
        $rows = LeadAttendance::with('user')->where('date', $date)->get()->keyBy('user_id');
        $members = $rotation->members();

        return [
            // Everybody who gets leads now, and anybody checked that day who no longer does.
            'people' => $members->concat($rows->pluck('user')->filter()->whereNotIn('id', $members->pluck('id')))->sortBy('name'),
            'rows' => $rows,
            'cutoff' => LeadAttendanceCheck::cutoffLabel(),
            'configured' => HrmsAttendance::configured(),
            'last' => LeadAttendanceCheck::last(),
        ];
    }
}; ?>

<div class="container-app anim-fade">
    <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:18px">
        <div style="max-width:640px;font-size:var(--fs-sm);color:var(--ink2);line-height:1.6">
            Anyone not checked in by <b class="tnum">{{ $cutoff }}</b> gets no new leads for the rest of the day, even if they come in later.
            Their uncontacted leads are shared out among the people who are here.
        </div>
        <input type="date" class="input tnum" wire:model.live="date" max="{{ LeadAttendance::today() }}" aria-label="Day" style="width:auto">
    </div>

    <div class="card" style="padding:14px 18px;margin-bottom:18px;font-size:var(--fs-sm);color:var(--ink2)">
        @if (! $configured)
            <b style="color:var(--due)">Not connected to the HRMS.</b> Nobody is checked until HRMS_URL, HRMS_EMAIL and HRMS_PASSWORD are set on the server.
        @elseif (! $last)
            Connected to the HRMS. The first check runs at {{ $cutoff }}.
        @else
            <b style="color:{{ $last['ok'] ? 'var(--paid)' : 'var(--due)' }}">Last check, {{ Clock::local($last['at'])->format('j M, H:i') }}:</b>
            {{ $last['message'] }}
        @endif
    </div>

    <div class="panel">
        <div class="scroll-x">
            <table class="table">
                <thead>
                    <tr><th>Person</th><th>HRMS code</th><th>Attendance</th><th>Checked in</th><th>Leads shared out</th></tr>
                </thead>
                <tbody>
                    @forelse ($people as $u)
                        @php $row = $rows->get($u->id); @endphp
                        <tr wire:key="att-{{ $u->id }}">
                            <td>
                                <div style="display:flex;align-items:center;gap:11px">
                                    <x-ui.avatar :name="$u->name" :size="32" />
                                    <span style="font-weight:600;color:var(--ink)">{{ $u->name }}</span>
                                </div>
                            </td>
                            <td>
                                @if ($u->trashed())
                                    <span class="tnum" style="color:var(--muted)">{{ $u->hrms_code ?? '—' }}</span>
                                @else
                                    <input class="input tnum" value="{{ $u->hrms_code }}" placeholder="e.g. BBT-12" maxlength="20" style="width:9em"
                                           aria-label="HRMS code for {{ $u->name }}" wire:change="setCode({{ $u->id }}, $event.target.value)">
                                @endif
                            </td>
                            <td>
                                @if ($row?->status === LeadAttendance::MISSING)
                                    <x-ui.pill tone="overdue" :dot="true">Not in by {{ $cutoff }}</x-ui.pill>
                                @elseif ($row)
                                    <x-ui.pill tone="paid" :dot="true">In on time</x-ui.pill>
                                @elseif (! $u->hrms_code)
                                    <span style="color:var(--muted)">Not linked, never checked</span>
                                @else
                                    <span style="color:var(--muted)">Not checked</span>
                                @endif
                            </td>
                            <td class="tnum">{{ $row?->checked_in_at ?? '—' }}</td>
                            <td class="tnum">{{ $row?->status === LeadAttendance::MISSING ? number_format($row->leads_moved) : '—' }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="empty-state">Nobody gets leads. Switch somebody on under "Gets leads" on the Staff page.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
