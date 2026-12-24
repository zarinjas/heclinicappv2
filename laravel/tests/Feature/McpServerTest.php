<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Branch;
use App\Models\Doctor;
use App\Models\McpAuditLog;
use App\Models\Patient;
use App\Models\Setting;
use App\Models\User;
use App\Services\McpService;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class McpServerTest extends TestCase
{
    use RefreshDatabase;

    private function enableMcp(): string
    {
        $token = 'hecl_'.str_repeat('a', 48);

        Setting::create(['key' => 'mcp_enabled', 'value' => '1']);
        Setting::create(['key' => 'mcp_token', 'value' => Crypt::encryptString($token)]);

        return $token;
    }

    private function rpc(string $token, array $payload)
    {
        return $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/mcp', $payload);
    }

    public function test_endpoint_requires_a_token(): void
    {
        Setting::create(['key' => 'mcp_enabled', 'value' => '1']);

        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(401);
    }

    public function test_endpoint_is_unavailable_when_disabled(): void
    {
        Setting::create(['key' => 'mcp_enabled', 'value' => '0']);
        Setting::create(['key' => 'mcp_token', 'value' => Crypt::encryptString('hecl_test')]);

        $this->withHeader('Authorization', 'Bearer hecl_test')
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertStatus(503);
    }

    public function test_initialize_returns_server_info(): void
    {
        $token = $this->enableMcp();

        $this->rpc($token, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-06-18'],
        ])
            ->assertOk()
            ->assertJsonPath('result.serverInfo.name', 'he-clinic-admin')
            ->assertJsonPath('result.serverInfo.version', McpService::SERVER_VERSION)
            ->assertJsonPath('result.protocolVersion', '2025-06-18');
    }

    public function test_tools_list_returns_tools(): void
    {
        $token = $this->enableMcp();

        $response = $this->rpc($token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list']);

        $response->assertOk();
        $names = array_column($response->json('result.tools'), 'name');
        $this->assertContains('send_campaign_notification', $names);
        $this->assertContains('list_registrations', $names);
        $tools = collect($response->json('result.tools'))->keyBy('name');
        $this->assertTrue($tools['list_registrations']['annotations']['readOnlyHint']);
        $this->assertFalse($tools['send_campaign_notification']['annotations']['readOnlyHint']);
    }

    public function test_connection_access_reports_write_tools_without_changing_data(): void
    {
        $token = $this->enableMcp();
        $response = $this->rpc($token, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'get_connection_access', 'arguments' => new \stdClass],
        ])->assertOk()->assertJsonPath('result.isError', false);
        $access = json_decode($response->json('result.content.0.text'), true);
        $this->assertSame('read_write', $access['server_access']);
        $this->assertFalse($access['admin_identity_linked']);
        $this->assertContains('save_clinic_record', $access['write_tools']);
        $this->assertContains('book_clinic_appointment', $access['write_tools']);
        $this->assertNotContains('save_clinic_record', $access['read_tools']);
        $this->assertDatabaseCount('cms_promotions', 0);
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_targeted_push_without_a_device_does_not_broadcast(): void
    {
        Patient::create(['name' => 'Other', 'telephone' => '60123456789', 'password' => bcrypt('secret123'), 'idplato' => 'other', 'fcm_token' => 'other-device']);
        Patient::create(['name' => 'Target', 'telephone' => '60123456780', 'password' => bcrypt('secret123'), 'idplato' => 'target']);

        $service = app(NotificationService::class);
        $method = new \ReflectionMethod($service, 'resolveDeviceTokens');

        $this->assertSame([], $method->invoke($service, ['patient_ids' => ['target']]));
        $this->assertSame(['other-device'], $method->invoke($service, []));
    }

    public function test_clinic_record_catalogue_reads_every_resource_and_validates_writes(): void
    {
        $token = $this->enableMcp();
        $call = function (string $name, array $arguments) use ($token): array {
            return $this->rpc($token, [
                'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
                'params' => ['name' => $name, 'arguments' => $arguments],
            ])->assertOk()->json('result');
        };
        $description = $call('describe_clinic_records', []);
        $this->assertFalse($description['isError'], $description['content'][0]['text']);
        $resources = json_decode($description['content'][0]['text'], true)['resources'];
        foreach (array_keys($resources) as $resource) {
            $result = $call('list_clinic_records', ['resource' => $resource]);
            $this->assertFalse($result['isError'], $resource.': '.$result['content'][0]['text']);
        }

        $created = $call('save_clinic_record', ['resource' => 'branches', 'values' => [
            'name' => 'Clinic MCP', 'is_active' => true, 'plato_facility_id' => 'MCP-test',
        ]]);
        $this->assertFalse($created['isError'], $created['content'][0]['text']);
        $id = json_decode($created['content'][0]['text'], true)['record']['id'];
        $updated = $call('save_clinic_record', ['resource' => 'branches', 'id' => $id, 'values' => ['phone' => '0123456789']]);
        $this->assertFalse($updated['isError'], $updated['content'][0]['text']);
        $this->assertDatabaseHas('branches', ['id' => $id, 'name' => 'Clinic MCP', 'phone' => '0123456789', 'is_active' => true]);
        $this->assertTrue($call('save_clinic_record', ['resource' => 'branches', 'id' => $id, 'values' => ['id' => 1234]])['isError']);
    }

    public function test_claude_token_attributes_patient_metadata_to_its_super_admin_owner(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $this->actingAs($admin)->post(route('admin.mcp.regenerate'))->assertRedirect();
        $token = Crypt::decryptString(Setting::where('key', 'mcp_token')->value('value'));
        $access = $this->rpc($token, [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
            'params' => ['name' => 'get_connection_access', 'arguments' => new \stdClass],
        ])->assertOk()->assertJsonPath('result.isError', false);
        $this->assertTrue(json_decode($access->json('result.content.0.text'), true)['admin_identity_linked']);
        $request = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'save_patient_metadata', 'arguments' => ['patient_id' => 'fake-patient', 'tags' => ['follow-up']],
        ]];

        $this->rpc($token, $request)->assertOk()->assertJsonPath('result.isError', false);
        $this->assertDatabaseHas('patient_metadata', ['patient_plato_uid' => 'fake-patient', 'updated_by' => $admin->id]);
        $this->rpc($token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            'name' => 'update_mobile_settings',
            'arguments' => ['settings' => ['branding_primary_color' => '#131C3C'], 'loyalty' => ['earn_rate' => 2]],
        ]])->assertOk()->assertJsonPath('result.isError', false);
        $this->assertDatabaseHas('settings', ['key' => 'branding_primary_color', 'value' => '#131C3C']);
        $this->assertDatabaseHas('loyalty_config', ['key_name' => 'earn_rate', 'value' => '2', 'updated_by' => $admin->id]);
        $this->rpc($token, ['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/call', 'params' => [
            'name' => 'update_mobile_settings',
            'arguments' => ['settings' => ['plato_api_token' => 'unexpected-value']],
        ]])->assertOk()->assertJsonPath('result.isError', true);
        $admin->update(['role' => User::ROLE_STAFF]);
        $this->rpc($token, $request)->assertUnauthorized();
    }

    public function test_mcp_books_and_cancels_appointments_via_plato(): void
    {
        $token = $this->enableMcp();
        $branch = Branch::create(['name' => 'Clinic', 'is_active' => true]);
        $doctor = Doctor::create(['name' => 'Doctor', 'branch_id' => $branch->id, 'is_active' => true]);
        $doctor->platoCalendars()->create(['plato_calendar_color_id' => 'calendar-1', 'is_active' => true]);
        config(['plato.base_url' => 'https://plato.example.test/api', 'plato.cache.store' => 'array', 'plato.cache.enabled' => false]);
        Http::preventStrayRequests();
        Http::fake([
            'plato.example.test/api/search/patient*' => Http::response([]),
            'plato.example.test/api/appointment' => Http::response(['id' => 'booking-1'], 201),
            'plato.example.test/api/appointment/booking-1/cancel' => Http::response([], 200),
        ]);

        $this->rpc($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'book_clinic_appointment', 'arguments' => [
                'patient_name' => 'Test Patient', 'patient_nric' => '123456789012', 'patient_phone' => '0123456789',
                'branch_id' => $branch->id, 'doctor_id' => $doctor->id,
                'appointment_date' => now()->addDay()->toDateString(), 'appointment_time' => '10:30',
            ],
        ]])->assertOk()->assertJsonPath('result.isError', false);
        Http::assertSent(fn ($request) => $request->url() === 'https://plato.example.test/api/appointment' && $request['color'] === 'calendar-1');
        $this->assertDatabaseHas('appointments', ['plato_appointment_id' => 'booking-1', 'status' => 'confirmed']);

        $this->rpc($token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            'name' => 'plato_cancel_appointment', 'arguments' => ['appointment_id' => 'booking-1', 'reason' => 'Test cancellation'],
        ]])->assertOk()->assertJsonPath('result.isError', false);
        $this->assertDatabaseHas('appointments', ['plato_appointment_id' => 'booking-1', 'status' => 'cancelled']);
    }

    public function test_mcp_whatsapp_uses_the_plato_workflow_and_leaves_message_out_of_the_audit_log(): void
    {
        $token = $this->enableMcp();
        $branch = Branch::create(['name' => 'Clinic', 'whatsapp_number' => '+60123456789']);
        config(['plato.base_url' => 'https://plato.example.test/api', 'plato.cache.store' => 'array', 'plato.cache.enabled' => false]);
        Http::preventStrayRequests();
        Http::fake(['plato.example.test/api/whatsapp/send' => Http::response(['sent' => true])]);

        $this->rpc($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => [
            'name' => 'plato_send_whatsapp', 'arguments' => [
                'branch_id' => $branch->id, 'recipient_phone' => '60123456780', 'message' => 'Test message',
            ],
        ]])->assertOk()->assertJsonPath('result.isError', false);

        Http::assertSent(fn ($request) => $request->url() === 'https://plato.example.test/api/whatsapp/send'
            && $request['phone'] === '60123456780' && $request['message'] === 'Test message');
        $this->assertSame([], McpAuditLog::where('tool', 'plato_send_whatsapp')->firstOrFail()->arguments);
    }

    public function test_initialized_notification_returns_202(): void
    {
        $token = $this->enableMcp();

        $this->rpc($token, ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'])
            ->assertStatus(202);
    }

    public function test_get_dashboard_stats_tool_runs(): void
    {
        $token = $this->enableMcp();
        Patient::create(['name' => 'Ali', 'telephone' => '60123456789', 'password' => bcrypt('secret123')]);

        $response = $this->rpc($token, [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => ['name' => 'get_dashboard_stats', 'arguments' => new \stdClass],
        ]);

        $response->assertOk()->assertJsonPath('result.isError', false);
        $this->assertStringContainsString('patients', $response->json('result.content.0.text'));
    }

    public function test_clinic_directory_and_appointments_tools_run(): void
    {
        $token = $this->enableMcp();
        $branch = Branch::create(['name' => 'Demo Branch', 'is_active' => true]);
        Doctor::create(['name' => 'Demo Doctor', 'branch_id' => $branch->id, 'is_active' => true]);
        Appointment::create(['patient_name' => 'Demo Patient', 'patient_phone' => '60123456789', 'appointment_date' => now()->toDateString(), 'appointment_time' => '10:00', 'status' => 'pending']);

        foreach (['list_branches' => 'Demo Branch', 'list_doctors' => 'Demo Doctor', 'list_appointments' => 'Demo Patient'] as $name => $expected) {
            $response = $this->rpc($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => new \stdClass]]);
            $response->assertOk()->assertJsonPath('result.isError', false);
            $this->assertStringContainsString($expected, $response->json('result.content.0.text'));
        }
        $this->assertStringNotContainsString('60123456789', $response->json('result.content.0.text'));
    }

    public function test_plato_search_uses_configured_proxy_and_does_not_log_patient_data(): void
    {
        $token = $this->enableMcp();
        config(['plato.base_url' => 'https://plato.example.test/api', 'plato.cache.store' => 'array', 'plato.cache.enabled' => false]);
        Http::fake(['plato.example.test/*' => Http::response([['name' => 'Patient Example']], 200)]);

        $response = $this->rpc($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'plato_search_patients', 'arguments' => ['name' => 'Patient Example']]]);
        $response->assertOk()->assertJsonPath('result.isError', false);
        $this->assertStringContainsString('Patient Example', $response->json('result.content.0.text'));
        $this->assertDatabaseHas('mcp_audit_logs', ['tool' => 'plato_search_patients', 'summary' => 'Tool completed.']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/search/patient') && $request['name'] === 'Patient Example');
    }

    public function test_mobile_article_is_created_as_draft_and_listed(): void
    {
        $token = $this->enableMcp();
        $create = $this->rpc($token, ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'create_mobile_article', 'arguments' => ['title' => 'Test article', 'body' => 'Test content']]]);
        $create->assertOk()->assertJsonPath('result.isError', false);
        $this->assertDatabaseHas('cms_articles', ['title' => 'Test article', 'status' => 'draft']);
        $list = $this->rpc($token, ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'list_mobile_content', 'arguments' => ['type' => 'articles']]]);
        $list->assertOk()->assertJsonPath('result.isError', false);
        $this->assertStringContainsString('Test article', $list->json('result.content.0.text'));
    }

    public function test_create_promotion_tool_creates_row_and_audit_log(): void
    {
        $token = $this->enableMcp();

        $response = $this->rpc($token, [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => [
                'name' => 'create_promotion',
                'arguments' => ['title' => 'Diskaun 20%', 'description' => 'Promo test'],
            ],
        ]);

        $response->assertOk()->assertJsonPath('result.isError', false);
        $this->assertDatabaseHas('cms_promotions', ['title' => 'Diskaun 20%']);
        $this->assertDatabaseHas('mcp_audit_logs', ['tool' => 'create_promotion', 'status' => 'success']);
    }

    public function test_list_registrations_filters_by_campaign(): void
    {
        $token = $this->enableMcp();

        Patient::create(['name' => 'Siti', 'telephone' => '60111111111', 'password' => bcrypt('secret123'), 'referred_by' => 'instagram_july']);
        Patient::create(['name' => 'Ahmad', 'telephone' => '60122222222', 'password' => bcrypt('secret123'), 'referred_by' => 'tiktok_raya']);

        $response = $this->rpc($token, [
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'tools/call',
            'params' => ['name' => 'list_registrations', 'arguments' => ['campaign' => 'instagram_july']],
        ]);

        $response->assertOk();
        $text = $response->json('result.content.0.text');
        $this->assertStringContainsString('Siti', $text);
        $this->assertStringNotContainsString('Ahmad', $text);
    }

    public function test_admin_mcp_page_renders_for_super_admin(): void
    {
        $this->enableMcp();

        $admin = new User([
            'name' => 'Admin',
            'email' => 'admin@example.com',
            'password' => bcrypt('password'),
            'role' => User::ROLE_SUPER_ADMIN,
        ]);
        $admin->save();

        $this->actingAs($admin)
            ->get('/admin/mcp')
            ->assertOk()
            ->assertSee('AI / MCP')
            ->assertSee('/api/mcp');
    }

    public function test_admin_mcp_page_forbidden_for_staff(): void
    {
        $staff = new User([
            'name' => 'Staff',
            'email' => 'staff@example.com',
            'password' => bcrypt('password'),
            'role' => User::ROLE_STAFF,
        ]);
        $staff->save();

        $this->actingAs($staff)
            ->get('/admin/mcp')
            ->assertForbidden();
    }

    public function test_unknown_tool_returns_tool_error(): void
    {
        $token = $this->enableMcp();

        $this->rpc($token, [
            'jsonrpc' => '2.0',
            'id' => 6,
            'method' => 'tools/call',
            'params' => ['name' => 'does_not_exist', 'arguments' => new \stdClass],
        ])
            ->assertOk()
            ->assertJsonPath('result.isError', true);
    }
}
