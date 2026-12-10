<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_dashboard_shows_operations_metrics_and_admin_only_navigation(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create();

        $this->actingAs($admin)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Admin dashboard')
            ->assertSee('Total users')
            ->assertSee('Active Fetch requests')
            ->assertSee('New users')
            ->assertSee('New listings')
            ->assertSee('Manage user roles')
            ->assertDontSee('>Buy</span>', false)
            ->assertDontSee('>Rent</span>', false)
            ->assertDontSee('Save for later')
            ->assertDontSee('List an item');
    }

    public function test_admins_are_redirected_from_web_marketplace_and_blocked_from_marketplace_api(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get('/')
            ->assertRedirect(route('admin.dashboard'));

        $this->actingAs($admin)
            ->get(route('listings.create'))
            ->assertRedirect(route('admin.dashboard'));

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/listings')
            ->assertForbidden();

        $this->getJson('/api/auth/me')->assertOk();
    }

    public function test_admin_dashboard_api_returns_counts_and_seven_day_trends(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create();

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/admin/dashboard')
            ->assertOk()
            ->assertJsonPath('data.metrics.total_users', 2)
            ->assertJsonPath('data.metrics.total_listings', 0)
            ->assertJsonCount(7, 'data.user_signups')
            ->assertJsonCount(7, 'data.new_listings');
    }
}
