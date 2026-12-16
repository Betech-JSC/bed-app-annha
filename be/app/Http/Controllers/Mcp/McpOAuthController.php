<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\McpOAuthAuthCode;
use App\Models\McpOAuthClient;
use App\Models\McpOAuthRefreshToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Laravel\Sanctum\PersonalAccessToken;

class McpOAuthController extends Controller
{
    /**
     * Dynamically derive the OAuth issuer / origin from the incoming request
     * so both crm.annha.vn and staging/local domains work seamlessly.
     */
    private function issuer(Request $request): string
    {
        return rtrim($request->getSchemeAndHttpHost(), '/');
    }

    /**
     * RFC 9728: OAuth 2.0 Protected Resource Metadata.
     * GET /.well-known/oauth-protected-resource
     * GET /.well-known/oauth-protected-resource/{path}
     */
    public function protectedResourceMetadata(Request $request): JsonResponse
    {
        if (! config('mcp.oauth.enabled', true)) {
            return response()->json(['error' => 'oauth_disabled'], 404);
        }

        $issuer = $this->issuer($request);

        return response()->json([
            'resource' => $issuer . '/mcp',
            'authorization_servers' => [$issuer],
            'scopes_supported' => array_values(config('mcp.valid_abilities', ['mcp:read', 'mcp:write', 'mcp:approve'])),
            'bearer_methods_supported' => ['header'],
        ], 200, $this->discoveryHeaders());
    }

    /**
     * RFC 8414: OAuth 2.0 Authorization Server Metadata.
     * GET /.well-known/oauth-authorization-server
     */
    public function authorizationServerMetadata(Request $request): JsonResponse
    {
        if (! config('mcp.oauth.enabled', true)) {
            return response()->json(['error' => 'oauth_disabled'], 404);
        }

        $issuer = $this->issuer($request);

        return response()->json([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer . '/oauth/authorize',
            'token_endpoint' => $issuer . '/oauth/token',
            'registration_endpoint' => $issuer . '/oauth/register',
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => array_values(config('mcp.valid_abilities', ['mcp:read', 'mcp:write', 'mcp:approve'])),
        ], 200, $this->discoveryHeaders());
    }

    /**
     * RFC 7591: OAuth 2.0 Dynamic Client Registration.
     * POST /oauth/register
     */
    public function registerClient(Request $request): JsonResponse
    {
        if (! config('mcp.oauth.enabled', true)) {
            return $this->oauthError('invalid_request', 'MCP OAuth is disabled.', 403);
        }

        $redirectUris = $request->input('redirect_uris');

        if (! is_array($redirectUris) || count($redirectUris) === 0) {
            return $this->oauthError('invalid_redirect_uri', 'redirect_uris must be a non-empty array of valid URLs.');
        }

        $normalizedUris = [];
        foreach ($redirectUris as $uri) {
            if (! is_string($uri) || ! $this->isAllowedRedirectUri($uri)) {
                return $this->oauthError('invalid_redirect_uri', 'One or more redirect_uris are invalid or not allowed.');
            }
            $normalizedUris[] = $uri;
        }
        $normalizedUris = array_values(array_unique($normalizedUris));

        $clientName = trim((string) $request->input('client_name', 'MCP Client'));
        if ($clientName === '') {
            $clientName = 'MCP Client';
        }
        $clientName = Str::limit($clientName, 150, '');

        $supportedGrants = ['authorization_code', 'refresh_token'];
        $requestedGrants = $request->input('grant_types');
        $grantTypes = is_array($requestedGrants)
            ? array_values(array_intersect($requestedGrants, $supportedGrants))
            : $supportedGrants;
        if (empty($grantTypes)) {
            $grantTypes = $supportedGrants;
        }

        $requestedResponses = $request->input('response_types');
        $responseTypes = is_array($requestedResponses)
            ? array_values(array_intersect($requestedResponses, ['code']))
            : ['code'];
        if (empty($responseTypes)) {
            $responseTypes = ['code'];
        }

        $allowedAuthMethods = ['none', 'client_secret_post', 'client_secret_basic'];
        $authMethod = (string) $request->input('token_endpoint_auth_method', 'none');
        if (! in_array($authMethod, $allowedAuthMethods, true)) {
            $authMethod = 'none';
        }

        $clientId = 'mcp_' . Str::random(32);
        $plainSecret = null;
        $secretHash = null;

        if ($authMethod !== 'none') {
            $plainSecret = Str::random(64);
            $secretHash = hash('sha256', $plainSecret);
        }

        $client = McpOAuthClient::create([
            'id' => $clientId,
            'client_name' => $clientName,
            'redirect_uris' => $normalizedUris,
            'grant_types' => $grantTypes,
            'response_types' => $responseTypes,
            'token_endpoint_auth_method' => $authMethod,
            'client_secret_hash' => $secretHash,
            'created_ip' => $request->ip(),
        ]);

        $payload = [
            'client_id' => $client->id,
            'client_id_issued_at' => $client->created_at?->timestamp ?? time(),
            'client_name' => $client->client_name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => $client->grant_types,
            'response_types' => $client->response_types,
            'token_endpoint_auth_method' => $client->token_endpoint_auth_method,
        ];

        if ($plainSecret !== null) {
            $payload['client_secret'] = $plainSecret;
        }

        return response()->json($payload, 201, [
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * OAuth 2.1 Authorization Endpoint (Consent + Login screen).
     * GET /oauth/authorize
     */
    public function showAuthorize(Request $request): View|Response|JsonResponse
    {
        if (! config('mcp.oauth.enabled', true)) {
            return response('MCP OAuth hiện đang tắt.', 403);
        }

        $validation = $this->validateAuthorizeParams($request);
        if ($validation['error'] !== null) {
            return response($validation['error'], 400);
        }

        /** @var McpOAuthClient $client */
        $client = $validation['client'];
        $scopes = $this->resolveEffectiveScopes((string) $request->query('scope', ''));
        $currentUser = $this->resolveSessionUser();

        return view('mcp.oauth-authorize', [
            'client' => $client,
            'scopes' => $scopes,
            'currentUser' => $currentUser,
            'params' => [
                'client_id' => (string) $request->query('client_id', ''),
                'redirect_uri' => (string) $request->query('redirect_uri', ''),
                'response_type' => (string) $request->query('response_type', 'code'),
                'scope' => (string) $request->query('scope', ''),
                'state' => (string) $request->query('state', ''),
                'code_challenge' => (string) $request->query('code_challenge', ''),
                'code_challenge_method' => (string) $request->query('code_challenge_method', 'S256'),
                'resource' => (string) $request->query('resource', ''),
            ],
        ]);
    }

    /**
     * OAuth 2.1 Authorization Approval / Login handler.
     * POST /oauth/authorize
     */
    public function approveAuthorize(Request $request): RedirectResponse|Response
    {
        if (! config('mcp.oauth.enabled', true)) {
            return response('MCP OAuth hiện đang tắt.', 403);
        }

        $validation = $this->validateAuthorizeParams($request);
        if ($validation['error'] !== null) {
            return response($validation['error'], 400);
        }

        /** @var McpOAuthClient $client */
        $client = $validation['client'];
        $redirectUri = (string) $request->input('redirect_uri', '');
        $state = (string) $request->input('state', '');

        if ($request->input('decision') === 'deny') {
            return redirect()->away($this->appendQueryParams($redirectUri, array_filter([
                'error' => 'access_denied',
                'error_description' => 'Người dùng đã từ chối cấp quyền kết nối.',
                'state' => $state !== '' ? $state : null,
            ], static fn ($v) => $v !== null)));
        }

        $user = $this->resolveSessionUser();

        if (! $user instanceof User) {
            $email = trim((string) $request->input('email', ''));
            $password = (string) $request->input('password', '');

            if ($email === '' || $password === '' || ! Auth::guard('web')->attempt(['email' => $email, 'password' => $password])) {
                $oauthQuery = array_filter([
                    'client_id' => (string) $request->input('client_id', ''),
                    'redirect_uri' => $redirectUri,
                    'response_type' => (string) $request->input('response_type', 'code'),
                    'scope' => (string) $request->input('scope', ''),
                    'state' => $state,
                    'code_challenge' => (string) $request->input('code_challenge', ''),
                    'code_challenge_method' => (string) $request->input('code_challenge_method', 'S256'),
                    'resource' => (string) $request->input('resource', ''),
                ], static fn ($v) => $v !== '');

                return redirect()
                    ->route('mcp.oauth.authorize', $oauthQuery)
                    ->withInput(['email' => $email])
                    ->withErrors(['email' => 'Email hoặc mật khẩu không chính xác. Vui lòng thử lại.']);
            }

            $request->session()->regenerate();
            $user = Auth::guard('web')->user();
        }

        if (! $user instanceof User) {
            return response('Không thể xác thực người dùng.', 401);
        }

        $scopes = $this->resolveEffectiveScopes((string) $request->input('scope', ''));
        $plainCode = Str::random(64);
        $ttlMinutes = max(1, (int) config('mcp.oauth.auth_code_ttl_minutes', 10));

        McpOAuthAuthCode::create([
            'code_hash' => hash('sha256', $plainCode),
            'client_id' => $client->id,
            'user_id' => $user->id,
            'redirect_uri' => $redirectUri,
            'scopes' => $scopes,
            'code_challenge' => (string) $request->input('code_challenge', ''),
            'code_challenge_method' => 'S256',
            'resource' => ($res = trim((string) $request->input('resource', ''))) !== '' ? $res : null,
            'expires_at' => now()->addMinutes($ttlMinutes),
        ]);

        return redirect()->away($this->appendQueryParams($redirectUri, array_filter([
            'code' => $plainCode,
            'state' => $state !== '' ? $state : null,
        ], static fn ($v) => $v !== null)));
    }

    /**
     * OAuth 2.1 Token Endpoint (authorization_code + rotating refresh_token).
     * POST /oauth/token
     */
    public function issueToken(Request $request): JsonResponse
    {
        if (! config('mcp.oauth.enabled', true)) {
            return $this->oauthError('invalid_request', 'MCP OAuth is disabled.', 403);
        }

        $grantType = (string) $request->input('grant_type', '');
        [$clientId, $clientSecret] = $this->extractClientCredentials($request);

        return match ($grantType) {
            'authorization_code' => $this->handleAuthorizationCodeGrant($request, $clientId, $clientSecret),
            'refresh_token' => $this->handleRefreshTokenGrant($request, $clientId, $clientSecret),
            default => $this->oauthError('unsupported_grant_type', 'Supported grant types: authorization_code, refresh_token.'),
        };
    }

    private function handleAuthorizationCodeGrant(Request $request, ?string $clientId, ?string $clientSecret): JsonResponse
    {
        $code = (string) $request->input('code', '');
        $redirectUri = (string) $request->input('redirect_uri', '');
        $codeVerifier = (string) $request->input('code_verifier', '');

        if ($code === '' || $redirectUri === '' || $codeVerifier === '' || $clientId === null || $clientId === '') {
            return $this->oauthError('invalid_request', 'Missing required parameters (code, redirect_uri, code_verifier, client_id).');
        }

        $client = McpOAuthClient::find($clientId);
        if (! $client instanceof McpOAuthClient) {
            return $this->oauthError('invalid_client', 'Unknown client_id.', 401);
        }

        if (! $this->verifyClientSecret($client, $clientSecret)) {
            return $this->oauthError('invalid_client', 'Client authentication failed.', 401);
        }

        $authCode = McpOAuthAuthCode::where('code_hash', hash('sha256', $code))->first();
        if (! $authCode instanceof McpOAuthAuthCode) {
            return $this->oauthError('invalid_grant', 'Authorization code is invalid.');
        }

        if ($authCode->consumed_at !== null || $authCode->expires_at->isPast()) {
            return $this->oauthError('invalid_grant', 'Authorization code has expired or was already used.');
        }

        if ($authCode->client_id !== $client->id || $authCode->redirect_uri !== $redirectUri) {
            return $this->oauthError('invalid_grant', 'Authorization code does not match client_id or redirect_uri.');
        }

        if (! $this->verifyPkceS256($codeVerifier, $authCode->code_challenge)) {
            return $this->oauthError('invalid_grant', 'PKCE code_verifier verification failed.');
        }

        // Atomic single-use consumption guard
        $consumed = McpOAuthAuthCode::where('id', $authCode->id)
            ->whereNull('consumed_at')
            ->update(['consumed_at' => now()]);

        if ($consumed !== 1) {
            return $this->oauthError('invalid_grant', 'Authorization code was already consumed.');
        }

        $user = $authCode->user;
        if (! $user instanceof User) {
            return $this->oauthError('invalid_grant', 'Associated user no longer exists.');
        }

        $scopes = is_array($authCode->scopes) && count($authCode->scopes) > 0
            ? array_values($authCode->scopes)
            : ['mcp:read'];

        return $this->mintTokenPair($user, $client, $scopes);
    }

    private function handleRefreshTokenGrant(Request $request, ?string $clientId, ?string $clientSecret): JsonResponse
    {
        $refreshToken = (string) $request->input('refresh_token', '');
        if ($refreshToken === '') {
            return $this->oauthError('invalid_request', 'Missing required parameter: refresh_token.');
        }

        $record = McpOAuthRefreshToken::where('token_hash', hash('sha256', $refreshToken))->first();
        if (! $record instanceof McpOAuthRefreshToken) {
            return $this->oauthError('invalid_grant', 'Refresh token is invalid.');
        }

        if ($record->revoked_at !== null || $record->expires_at->isPast()) {
            return $this->oauthError('invalid_grant', 'Refresh token has expired or been revoked.');
        }

        if ($clientId !== null && $clientId !== '' && $record->client_id !== $clientId) {
            return $this->oauthError('invalid_grant', 'Refresh token does not belong to this client.');
        }

        $client = McpOAuthClient::find($record->client_id);
        if (! $client instanceof McpOAuthClient) {
            return $this->oauthError('invalid_client', 'Client no longer exists.', 401);
        }

        if (! $this->verifyClientSecret($client, $clientSecret)) {
            return $this->oauthError('invalid_client', 'Client authentication failed.', 401);
        }

        // Atomic rotation guard: revoke old refresh token once
        $revoked = McpOAuthRefreshToken::where('id', $record->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        if ($revoked !== 1) {
            return $this->oauthError('invalid_grant', 'Refresh token was already used.');
        }

        // Clean up the previous Sanctum access token so tokens do not pile up
        if ($record->personal_access_token_id !== null) {
            PersonalAccessToken::where('id', $record->personal_access_token_id)->delete();
        }

        $user = $record->user;
        if (! $user instanceof User) {
            return $this->oauthError('invalid_grant', 'Associated user no longer exists.');
        }

        $scopes = is_array($record->scopes) && count($record->scopes) > 0
            ? array_values($record->scopes)
            : ['mcp:read'];

        return $this->mintTokenPair($user, $client, $scopes);
    }

    /**
     * Create a fresh Sanctum access token + rotated refresh token pair.
     *
     * @param  array<int, string>  $scopes
     */
    private function mintTokenPair(User $user, McpOAuthClient $client, array $scopes): JsonResponse
    {
        $accessTtlMinutes = max(1, (int) config('mcp.oauth.access_token_ttl_minutes', 10080));
        $refreshTtlDays = max(1, (int) config('mcp.oauth.refresh_token_ttl_days', 180));

        $accessExpiresAt = now()->addMinutes($accessTtlMinutes);
        $tokenName = Str::limit('mcp-oauth:' . $client->client_name, 190, '');

        $newAccessToken = $user->createToken($tokenName, $scopes, $accessExpiresAt);

        $refreshPlain = Str::random(80);
        McpOAuthRefreshToken::create([
            'token_hash' => hash('sha256', $refreshPlain),
            'client_id' => $client->id,
            'user_id' => $user->id,
            'personal_access_token_id' => $newAccessToken->accessToken->id,
            'scopes' => $scopes,
            'expires_at' => now()->addDays($refreshTtlDays),
        ]);

        return response()->json([
            'access_token' => $newAccessToken->plainTextToken,
            'token_type' => 'Bearer',
            'expires_in' => $accessTtlMinutes * 60,
            'refresh_token' => $refreshPlain,
            'scope' => implode(' ', $scopes),
        ], 200, [
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * Validate GET/POST /oauth/authorize request parameters against registered client.
     *
     * @return array{client: McpOAuthClient|null, error: string|null}
     */
    private function validateAuthorizeParams(Request $request): array
    {
        $responseType = (string) $request->input('response_type', '');
        $clientId = (string) $request->input('client_id', '');
        $redirectUri = (string) $request->input('redirect_uri', '');
        $codeChallenge = (string) $request->input('code_challenge', '');
        $codeChallengeMethod = (string) $request->input('code_challenge_method', '');

        if ($responseType !== 'code') {
            return ['client' => null, 'error' => 'Tham số response_type không hợp lệ (chỉ hỗ trợ "code").'];
        }

        if ($clientId === '') {
            return ['client' => null, 'error' => 'Thiếu tham số client_id.'];
        }

        $client = McpOAuthClient::find($clientId);
        if (! $client instanceof McpOAuthClient) {
            return ['client' => null, 'error' => 'Client OAuth không tồn tại hoặc chưa được đăng ký.'];
        }

        $registeredUris = is_array($client->redirect_uris) ? $client->redirect_uris : [];
        if ($redirectUri === '' || ! in_array($redirectUri, $registeredUris, true)) {
            return ['client' => null, 'error' => 'Tham số redirect_uri không khớp với danh sách đã đăng ký của client.'];
        }

        if ($codeChallenge === '' || $codeChallengeMethod !== 'S256') {
            return ['client' => null, 'error' => 'OAuth 2.1 yêu cầu PKCE với code_challenge và code_challenge_method=S256.'];
        }

        return ['client' => $client, 'error' => null];
    }

    /**
     * Intersect requested OAuth scopes with valid MCP abilities; apply safe defaults when omitted.
     *
     * @return array<int, string>
     */
    private function resolveEffectiveScopes(string $requestedScope): array
    {
        $validAbilities = array_values(config('mcp.valid_abilities', ['mcp:read', 'mcp:write', 'mcp:approve']));
        $requested = array_values(array_filter(preg_split('/\s+/', trim($requestedScope)) ?: []));

        $matched = array_values(array_intersect($requested, $validAbilities));

        if (! empty($matched)) {
            return $matched;
        }

        $defaults = ['mcp:read'];
        if (config('mcp.allow_write', false)) {
            $defaults[] = 'mcp:write';
        }
        if (config('mcp.allow_approve', false)) {
            $defaults[] = 'mcp:approve';
        }

        return array_values(array_intersect($defaults, $validAbilities));
    }

    /**
     * Resolve currently logged-in CRM/web user if a session already exists.
     */
    private function resolveSessionUser(): ?User
    {
        $webUser = Auth::guard('web')->user();
        if ($webUser instanceof User) {
            return $webUser;
        }

        $adminUser = Auth::guard('admin')->user();
        if ($adminUser instanceof User) {
            return $adminUser;
        }

        return null;
    }

    /**
     * Extract client_id and optional client_secret from HTTP Basic Auth or request body.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function extractClientCredentials(Request $request): array
    {
        $authHeader = (string) $request->header('Authorization', '');
        if (Str::startsWith($authHeader, 'Basic ')) {
            $decoded = base64_decode(substr($authHeader, 6), true);
            if ($decoded !== false && str_contains($decoded, ':')) {
                [$basicId, $basicSecret] = explode(':', $decoded, 2);

                return [urldecode($basicId), urldecode($basicSecret)];
            }
        }

        $clientId = $request->input('client_id');
        $clientSecret = $request->input('client_secret');

        return [
            is_string($clientId) ? $clientId : null,
            is_string($clientSecret) ? $clientSecret : null,
        ];
    }

    private function verifyClientSecret(McpOAuthClient $client, ?string $providedSecret): bool
    {
        if ($client->token_endpoint_auth_method === 'none') {
            return true;
        }

        if ($providedSecret === null || $providedSecret === '' || $client->client_secret_hash === null) {
            return false;
        }

        return hash_equals($client->client_secret_hash, hash('sha256', $providedSecret));
    }

    private function verifyPkceS256(string $codeVerifier, string $codeChallenge): bool
    {
        if (strlen($codeVerifier) < 43 || strlen($codeVerifier) > 128) {
            return false;
        }

        $computed = rtrim(strtr(base64_encode(hash('sha256', $codeVerifier, true)), '+/', '-_'), '=');

        return hash_equals($codeChallenge, $computed);
    }

    private function isAllowedRedirectUri(string $uri): bool
    {
        if (filter_var($uri, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        $parts = parse_url($uri);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($host === '') {
            return false;
        }

        $isLocalhost = in_array($host, ['localhost', '127.0.0.1'], true);
        if ($scheme !== 'https' && ! ($scheme === 'http' && $isLocalhost)) {
            return false;
        }

        $allowedDomains = config('mcp.redirect_domains', ['*']);
        if (! is_array($allowedDomains) || in_array('*', $allowedDomains, true)) {
            return true;
        }

        foreach ($allowedDomains as $pattern) {
            $pattern = strtolower(trim((string) $pattern));
            if ($pattern === '') {
                continue;
            }
            if ($pattern === $host) {
                return true;
            }
            if (Str::startsWith($pattern, '*.') && Str::endsWith($host, substr($pattern, 1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Safely append query parameters to a redirect_uri that may already contain a query string.
     *
     * @param  array<string, string>  $params
     */
    private function appendQueryParams(string $url, array $params): string
    {
        if (empty($params)) {
            return $url;
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url . $separator . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    private function oauthError(string $error, string $description, int $status = 400): JsonResponse
    {
        return response()->json([
            'error' => $error,
            'error_description' => $description,
        ], $status, [
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function discoveryHeaders(): array
    {
        return [
            'Access-Control-Allow-Origin' => '*',
            'Access-Control-Allow-Methods' => 'GET, OPTIONS',
            'Access-Control-Allow-Headers' => 'Content-Type, Authorization',
            'Cache-Control' => 'public, max-age=300',
        ];
    }
}
