<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Volt\Volt;
use Tests\TestCase;

class LeadsTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        $this->seed(RolePermissionSeeder::class);

        return User::factory()->create(['role_id' => 'admin']);
    }

    public function test_a_new_lead_lands_in_unread_and_can_be_moved_along(): void
    {
        $user = $this->admin();

        Volt::actingAs($user)->test('pages.leads')
            ->set('fName', 'Ayesha')->call('save')
            ->assertSee('Ayesha');

        $lead = Lead::firstOrFail();
        $this->assertSame('unread', $lead->stage);

        Volt::actingAs($user)->test('pages.leads')
            ->call('move', $lead->id, 'demo')
            ->call('setTab', 'demo')
            ->assertSee('Ayesha');

        $this->assertSame('demo', $lead->fresh()->stage);
    }

    public function test_leads_can_be_filtered_by_when_they_came_in(): void
    {
        $user = $this->admin();

        // 2026-12-16 10:00 in Lahore.
        $this->travelTo(Carbon::parse('2026-12-16 05:00:00', 'UTC'));

        $at = fn (string $local) => Carbon::parse($local, 'Asia/Karachi')->utc();
        foreach ([
            'Early Bird' => '2026-12-16 02:00', // still 15 Dec in UTC, but today in Lahore
            'Yasir' => '2026-12-15 18:00',
            'Week Old' => '2026-12-11 09:00',
            'Ancient' => '2025-06-01 09:00',
        ] as $name => $local) {
            Lead::create(['name' => $name])->forceFill(['created_at' => $at($local)])->save();
        }

        $page = Volt::actingAs($user)->test('pages.leads');

        $page->set('period', 'today')
            ->assertSee('Early Bird')->assertDontSee('Yasir')->assertDontSee('Week Old');

        $page->set('period', 'yesterday')
            ->assertSee('Yasir')->assertDontSee('Early Bird')->assertDontSee('Week Old');

        $page->set('period', 'week')
            ->assertSee('Early Bird')->assertSee('Yasir')->assertSee('Week Old')->assertDontSee('Ancient');

        $page->set('period', '')->assertSee('Ancient');
    }

    public function test_the_page_is_closed_without_the_permission(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Role::create(['id' => 'nobody', 'name' => 'Nobody', 'is_system' => false, 'tone' => 'navy']);
        $user = User::factory()->create(['role_id' => 'nobody']);

        $this->actingAs($user)->get('/leads')->assertForbidden();
    }
}
