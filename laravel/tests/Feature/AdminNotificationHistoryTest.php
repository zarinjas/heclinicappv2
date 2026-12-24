<?php

namespace Tests\Feature;

use App\Models\NotificationLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminNotificationHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_notification_history_and_detail_render_existing_records(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $notification = NotificationLog::create([
            'type' => 'manual',
            'title' => 'History regression test',
            'body' => 'Stored notification body',
            'target_type' => 'all',
            'channels' => ['push', 'in_app'],
            'status' => 'sent',
            'sent_at' => now(),
            'delivered_count' => 2,
            'failed_count' => 1,
        ]);

        $this->actingAs($admin)->get('/admin/notifications')
            ->assertOk()
            ->assertSee('History regression test')
            ->assertSee('2 delivered')
            ->assertSee('1 failed');
        $this->get('/admin/notifications/'.$notification->id)
            ->assertOk()
            ->assertSee('History regression test');
    }

    public function test_notification_history_renders_when_empty(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);

        $this->actingAs($admin)->get('/admin/notifications')
            ->assertOk()
            ->assertSee('No notifications found.');
    }
}
