<?php

namespace Tests\Feature;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpOAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $private);
        config(['passport.private_key' => $private, 'passport.public_key' => openssl_pkey_get_details($key)['key']]);
        Setting::updateOrCreate(['key' => 'mcp_enabled'], ['value' => '1']);
    }

    public function test_chatgpt_oauth_flow_can_connect_and_non_admin_cannot_authorize(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/api/mcp')->assertOk()->assertJsonPath('resource', url('/api/mcp'));
        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertJsonPath('code_challenge_methods_supported.0', 'S256');
        $registration = $this->postJson('/oauth/register', ['client_name' => 'ChatGPT demo', 'redirect_uris' => ['https://chatgpt.com/connector/oauth/test']])->assertStatus(201);
        $client = $registration->json('client_id');
        $verifier = str_repeat('A', 64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $params = http_build_query(['response_type' => 'code', 'client_id' => $client, 'redirect_uri' => 'https://chatgpt.com/connector/oauth/test', 'scope' => 'mcp:use', 'state' => 'test-state', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256', 'resource' => url('/api/mcp')]);
        $staff = User::factory()->create(['role' => User::ROLE_STAFF]);
        $this->actingAs($staff)->get('/oauth/authorize?'.$params)->assertForbidden();
        $admin = User::factory()->create(['role' => User::ROLE_SUPER_ADMIN]);
        $response = $this->actingAs($admin)->get('/oauth/authorize?'.$params)->assertOk();
        $response->assertSee('Benarkan sambungan AI');
        $authToken = session('authToken');
        $approval = $this->post('/oauth/authorize', ['auth_token' => $authToken])->assertRedirect();
        parse_str(parse_url($approval->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertSame('test-state', $query['state']);
        $this->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => 'https://chatgpt.com/connector/oauth/test', 'code_verifier' => str_repeat('B', 64), 'code' => $query['code']], ['Accept' => 'application/json'])->assertStatus(400);
        $tokenResponse = $this->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => 'https://chatgpt.com/connector/oauth/test', 'code_verifier' => $verifier, 'code' => $query['code'], 'resource' => url('/api/mcp')], ['Accept' => 'application/json'])->assertOk();
        $token = $tokenResponse->json('access_token');
        $this->withHeader('Authorization', 'Bearer '.$token)
            ->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])
            ->assertOk()
            ->assertJsonFragment(['name' => 'save_clinic_record']);
        Setting::where('key', 'mcp_enabled')->update(['value' => '0']);
        $this->withHeader('Authorization', 'Bearer '.$token)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertStatus(503);
        Setting::where('key', 'mcp_enabled')->update(['value' => '1']);
        $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $tokenResponse->json('refresh_token')], ['Accept' => 'application/json'])->assertOk()->assertJsonStructure(['access_token', 'refresh_token']);
        $admin->update(['role' => User::ROLE_STAFF]);
        $this->app['auth']->forgetGuards();
        $this->withHeader('Authorization', 'Bearer '.$token)->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/list'])->assertUnauthorized();
    }

    public function test_registration_rejects_untrusted_redirect(): void
    {
        $this->postJson('/oauth/register', ['redirect_uris' => ['https://example.com/callback']])->assertStatus(400);
    }
}
