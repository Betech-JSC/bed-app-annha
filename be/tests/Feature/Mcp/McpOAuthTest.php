<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Models\McpOAuthClient;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class McpOAuthTest extends McpTestCase
{
    private const CLAUDE_REDIRECT_URI = 'https://claude.ai/api/mcp/auth_callback';

    protected function setUp(): void
    {
        parent::setUp();

        $this->configureMcpFlags(enabled: true, allowWrite: false, allowApprove: false);
        config([
            'mcp.oauth.enabled' => true,
            'mcp.oauth.access_token_ttl_minutes' => 10080,
            'mcp.oauth.refresh_token_ttl_days' => 180,
            'mcp.oauth.auth_code_ttl_minutes' => 10,
            'mcp.redirect_domains' => ['*'],
        ]);
    }

    /**
     * Generate a valid RFC 7636 PKCE verifier (43..128 chars) and S256 challenge.
     *
     * @return array{verifier: string, challenge: string}
     */
    private function generatePkcePair(): array
    {
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return [
            'verifier' => $verifier,
            'challenge' => $challenge,
        ];
    }

    /**
     * Register a dynamic OAuth client for tests.
     *
     * @param  array<int, string>  $redirectUris
     * @return array<string, mixed>
     */
    private function registerTestClient(
        array $redirectUris = [self::CLAUDE_REDIRECT_URI],
        string $clientName = 'Claude App Test'
    ): array {
        $res = $this->postJson('/oauth/register', [
            'client_name' => $clientName,
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
        ]);

        $res->assertStatus(201);

        return $res->json();
    }

    /**
     * Parse query parameters from a Redirect location header.
     *
     * @return array<string, string>
     */
    private function parseLocationQuery(string $location): array
    {
        $queryString = (string) parse_url($location, PHP_URL_QUERY);
        $params = [];
        parse_str($queryString, $params);

        return array_map('strval', $params);
    }

    public function test_unauthenticated_mcp_request_returns_401_with_www_authenticate_resource_metadata(): void
    {
        $response = $this->mcpJsonRpc('initialize', [
            'protocolVersion' => '2025-03-26',
            'capabilities' => [],
            'clientInfo' => ['name' => 'claude', 'version' => '1.0'],
        ]);

        $response->assertStatus(401);
        $wwwAuth = (string) $response->headers->get('WWW-Authenticate', '');
        $this->assertStringContainsString('Bearer', $wwwAuth);
        $this->assertStringContainsString('resource_metadata=', $wwwAuth);
        $this->assertStringContainsString('/.well-known/oauth-protected-resource', $wwwAuth);
    }

    public function test_discovery_metadata_endpoints_return_valid_rfc9728_and_rfc8414_json(): void
    {
        $origin = 'https://crm.annha.vn';

        // RFC 9728 root
        $resRoot = $this->getJson("{$origin}/.well-known/oauth-protected-resource");
        $resRoot->assertStatus(200)
            ->assertJson([
                'resource' => "{$origin}/mcp",
                'authorization_servers' => [$origin],
                'bearer_methods_supported' => ['header'],
            ]);
        $this->assertContains('mcp:read', $resRoot->json('scopes_supported'));

        // RFC 9728 path-suffixed (/mcp)
        $resPath = $this->getJson("{$origin}/.well-known/oauth-protected-resource/mcp");
        $resPath->assertStatus(200)
            ->assertJson([
                'resource' => "{$origin}/mcp",
                'authorization_servers' => [$origin],
                'bearer_methods_supported' => ['header'],
            ]);

        // RFC 8414 Authorization Server Metadata
        $resAuthServer = $this->getJson("{$origin}/.well-known/oauth-authorization-server");
        $resAuthServer->assertStatus(200)
            ->assertJson([
                'issuer' => $origin,
                'authorization_endpoint' => "{$origin}/oauth/authorize",
                'token_endpoint' => "{$origin}/oauth/token",
                'registration_endpoint' => "{$origin}/oauth/register",
                'response_types_supported' => ['code'],
                'grant_types_supported' => ['authorization_code', 'refresh_token'],
                'code_challenge_methods_supported' => ['S256'],
            ]);
    }

    public function test_dynamic_client_registration_accepts_claude_https_and_rejects_insecure_non_localhost(): void
    {
        // Valid HTTPS callback for Claude
        $ok = $this->postJson('/oauth/register', [
            'client_name' => 'Claude Desktop',
            'redirect_uris' => [self::CLAUDE_REDIRECT_URI],
            'token_endpoint_auth_method' => 'none',
        ]);

        $ok->assertStatus(201)
            ->assertJsonStructure([
                'client_id',
                'client_id_issued_at',
                'client_name',
                'redirect_uris',
                'grant_types',
                'response_types',
                'token_endpoint_auth_method',
            ]);

        $clientId = (string) $ok->json('client_id');
        $this->assertStringStartsWith('mcp_', $clientId);
        $this->assertNotNull(McpOAuthClient::find($clientId));

        // Reject non-HTTPS non-localhost redirect URI
        $bad = $this->postJson('/oauth/register', [
            'client_name' => 'Insecure Client',
            'redirect_uris' => ['http://evil.example.com/callback'],
        ]);

        $bad->assertStatus(400)
            ->assertJson([
                'error' => 'invalid_redirect_uri',
            ]);
    }

    public function test_full_oauth_pkce_s256_flow_issues_sanctum_token_and_authorizes_mcp_initialize(): void
    {
        $user = $this->createMcpUser();
        $client = $this->registerTestClient();
        $pkce = $this->generatePkcePair();
        $state = 'state-' . Str::random(16);

        // Step 1: GET /oauth/authorize renders login/consent screen
        $authorizeGet = $this->get('/oauth/authorize?' . http_build_query([
            'client_id' => $client['client_id'],
            'redirect_uri' => self::CLAUDE_REDIRECT_URI,
            'response_type' => 'code',
            'scope' => 'mcp:read',
            'state' => $state,
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
        ]));

        $authorizeGet->assertStatus(200);
        $authorizeGet->assertSee('Kết nối BED CRM An Nha với AI', false);
        $authorizeGet->assertSee($client['client_name'], false);

        // Step 2: POST /oauth/authorize with email + password + allow
        $authorizePost = $this->post('/oauth/authorize', [
            'client_id' => $client['client_id'],
            'redirect_uri' => self::CLAUDE_REDIRECT_URI,
            'response_type' => 'code',
            'scope' => 'mcp:read',
            'state' => $state,
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
            'email' => $user->email,
            'password' => 'SecretPass123!',
            'decision' => 'allow',
        ]);

        $authorizePost->assertStatus(302);
        $location = (string) $authorizePost->headers->get('Location', '');
        $this->assertStringStartsWith(self::CLAUDE_REDIRECT_URI . '?', $location);

        $callbackQuery = $this->parseLocationQuery($location);
        $this->assertSame($state, $callbackQuery['state'] ?? null);
        $this->assertNotEmpty($callbackQuery['code'] ?? '');
        $authCode = $callbackQuery['code'];

        // Step 3: POST /oauth/token (authorization_code + PKCE verifier)
        $tokenRes = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'redirect_uri' => self::CLAUDE_REDIRECT_URI,
            'code' => $authCode,
            'code_verifier' => $pkce['verifier'],
        ]);

        $tokenRes->assertStatus(200)
            ->assertJsonStructure([
                'access_token',
                'token_type',
                'expires_in',
                'refresh_token',
                'scope',
            ])
            ->assertJson([
                'token_type' => 'Bearer',
                'scope' => 'mcp:read',
            ]);
        $this->assertStringContainsString('no-store', (string) $tokenRes->headers->get('Cache-Control', ''));

        $accessToken = (string) $tokenRes->json('access_token');
        $this->assertNotSame('', $accessToken);

        // Step 4: Use issued access_token on POST /mcp JSON-RPC initialize
        Auth::guard('web')->logout();
        $mcpRes = $this->mcpJsonRpc('initialize', [
            'protocolVersion' => '2025-03-26',
            'capabilities' => [],
            'clientInfo' => ['name' => 'claude', 'version' => '1.0'],
        ], $accessToken);

        $mcpRes->assertStatus(200);
        $json = $mcpRes->json();
        $this->assertArrayNotHasKey('error', $json);
        $this->assertArrayHasKey('result', $json);
        $this->assertArrayHasKey('serverInfo', $json['result']);
    }

    public function test_auth_code_replay_wrong_pkce_verifier_and_user_denial_are_rejected(): void
    {
        $user = $this->createMcpUser();
        $client = $this->registerTestClient();
        $pkce = $this->generatePkcePair();
        $state = 'deny-state-123';

        // Case A: decision=deny redirects with error=access_denied
        $denyRes = $this->post('/oauth/authorize', [
            'client_id' => $client['client_id'],
            'redirect_uri' => self::CLAUDE_REDIRECT_URI,
            'response_type' => 'code',
            'scope' => 'mcp:read',
            'state' => $state,
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
            'decision' => 'deny',
        ]);

        $denyRes->assertStatus(302);
        $denyQuery = $this->parseLocationQuery((string) $denyRes->headers->get('Location', ''));
        $this->assertSame('access_denied', $denyQuery['error'] ?? null);
        $this->assertSame($state, $denyQuery['state'] ?? null);

        // Issue a real code for PKCE & replay tests
        $allowRes = $this->post('/oauth/authorize', [
            'client_id' => $client['client_id'],
            'redirect_uri' => self::CLAUDE_REDIRECT_URI,
            'response_type' => 'code',
            'scope' => 'mcp:read',
            'state' => 'pkce-state',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
            'email' => $user->email,
            'password' => 'SecretPass123!',
            'decision' => 'allow',
        ]);

        $allowRes->assertStatus(302);
        $authCode = $this->parseLocationQuery((string) $allowRes->headers->get('Location', ''))['code'] ?? '';
        $this->assertNotSame('', $authCode);

        // Case B: Wrong PKCE code_verifier -> 400 invalid_grant
        $wrongVerifierRes = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'redirect_uri' => self::CLAUDE_REDIRECT_URI,
            'code' => $authCode,
            'code_verifier' => Str::random(64),
        ]);

        $wrongVerifierRes->assertStatus(400)
            ->assertJson(['error' => 'invalid_grant']);

        // Valid first exchange succeeds
        $firstExchange = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'redirect_uri' => self::CLAUDE_REDIRECT_URI,
            'code' => $authCode,
            'code_verifier' => $pkce['verifier'],
        ]);
        $firstExchange->assertStatus(200);

        // Case C: Auth code replay -> 400 invalid_grant
        $replayRes = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'redirect_uri' => self::CLAUDE_REDIRECT_URI,
            'code' => $authCode,
            'code_verifier' => $pkce['verifier'],
        ]);

        $replayRes->assertStatus(400)
            ->assertJson(['error' => 'invalid_grant']);
    }

    public function test_refresh_token_rotation_issues_new_pair_revokes_old_and_new_access_token_works_on_mcp(): void
    {
        $user = $this->createMcpUser();
        $client = $this->registerTestClient();
        $pkce = $this->generatePkcePair();

        // Authorize and mint initial token pair
        $allowRes = $this->post('/oauth/authorize', [
            'client_id' => $client['client_id'],
            'redirect_uri' => self::CLAUDE_REDIRECT_URI,
            'response_type' => 'code',
            'scope' => 'mcp:read',
            'state' => 'refresh-state',
            'code_challenge' => $pkce['challenge'],
            'code_challenge_method' => 'S256',
            'email' => $user->email,
            'password' => 'SecretPass123!',
            'decision' => 'allow',
        ]);
        $authCode = $this->parseLocationQuery((string) $allowRes->headers->get('Location', ''))['code'] ?? '';

        $initialRes = $this->postJson('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $client['client_id'],
            'redirect_uri' => self::CLAUDE_REDIRECT_URI,
            'code' => $authCode,
            'code_verifier' => $pkce['verifier'],
        ]);
        $initialRes->assertStatus(200);

        $oldAccessToken = (string) $initialRes->json('access_token');
        $oldRefreshToken = (string) $initialRes->json('refresh_token');

        // Rotate via refresh_token
        $rotatedRes = $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client['client_id'],
            'refresh_token' => $oldRefreshToken,
        ]);

        $rotatedRes->assertStatus(200)
            ->assertJsonStructure([
                'access_token',
                'token_type',
                'expires_in',
                'refresh_token',
                'scope',
            ]);

        $newAccessToken = (string) $rotatedRes->json('access_token');
        $newRefreshToken = (string) $rotatedRes->json('refresh_token');

        $this->assertNotSame($oldAccessToken, $newAccessToken);
        $this->assertNotSame($oldRefreshToken, $newRefreshToken);

        // Old refresh token rejected on reuse
        $reuseRes = $this->postJson('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $client['client_id'],
            'refresh_token' => $oldRefreshToken,
        ]);
        $reuseRes->assertStatus(400)
            ->assertJson(['error' => 'invalid_grant']);

        // Old access token was revoked/deleted -> 401 on /mcp
        Auth::guard('web')->logout();
        $oldTokenMcp = $this->mcpJsonRpc('initialize', [
            'protocolVersion' => '2025-03-26',
            'capabilities' => [],
            'clientInfo' => ['name' => 'claude', 'version' => '1.0'],
        ], $oldAccessToken);
        $oldTokenMcp->assertStatus(401);

        // New access token works on /mcp
        $newTokenMcp = $this->mcpJsonRpc('initialize', [
            'protocolVersion' => '2025-03-26',
            'capabilities' => [],
            'clientInfo' => ['name' => 'claude', 'version' => '1.0'],
        ], $newAccessToken);
        $newTokenMcp->assertStatus(200);
        $this->assertArrayHasKey('result', $newTokenMcp->json());
    }
}
