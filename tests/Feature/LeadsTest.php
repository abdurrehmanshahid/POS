<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

    public function test_moving_a_lead_out_of_unread_to_any_stage_counts_as_contacting_it_once(): void
    {
        $user = $this->admin();
        $other = User::factory()->create(['role_id' => 'admin']);
        $lead = Lead::create(['name' => 'Ayesha', 'source' => 'manual', 'stage' => 'unread', 'assigned_to' => $user->id]);

        // Straight from Initial to Interested: that is a contact.
        Volt::actingAs($user)->test('pages.leads')->call('move', $lead->id, 'interested');
        $lead->refresh();
        $this->assertSame($user->id, $lead->contacted_by);
        $this->assertNotNull($lead->contacted_at);
        $first = $lead->contacted_at;

        // Moved about later, even back to Contacted by someone else: still the first contact.
        $this->travel(10)->minutes();
        Volt::actingAs($other)->test('pages.leads')
            ->call('move', $lead->id, 'contacted')
            ->call('move', $lead->id, 'not_interested');
        $lead->refresh();
        $this->assertSame($user->id, $lead->contacted_by);
        $this->assertTrue($first->equalTo($lead->contacted_at));
        $this->assertSame(1, Lead::whereNotNull('contacted_by')->count());
    }

    public function test_the_page_is_closed_without_the_permission(): void
    {
        $this->seed(RolePermissionSeeder::class);
        Role::create(['id' => 'nobody', 'name' => 'Nobody', 'is_system' => false, 'tone' => 'navy']);
        $user = User::factory()->create(['role_id' => 'nobody']);

        $this->actingAs($user)->get('/leads')->assertForbidden();
    }
}
