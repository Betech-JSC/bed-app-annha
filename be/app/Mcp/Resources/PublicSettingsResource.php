<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use App\Constants\Permissions;
use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use App\Models\Setting;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;

class PublicSettingsResource extends Resource
{
    protected string $name = 'public_settings';

    protected string $title = 'Cấu hình công khai (Allowlist Only)';

    protected string $description = 'Trả về các cấu hình hệ thống công khai thuộc config("mcp.public_setting_allowlist") và đã lọc qua McpRedactor::filterSettings(). Không bao giờ lộ API key, secret hay mật khẩu SMTP.';

    protected string $uri = 'bedcrm://settings/public';

    protected string $mimeType = 'application/json';

    public function handle(Request $request, McpAuthorizer $authorizer): Response
    {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read', Permissions::SETTINGS_VIEW);
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        /** @var array<int, string> $allowlist */
        $allowlist = config('mcp.public_setting_allowlist', []);

        $settings = $allowlist === []
            ? collect()
            : Setting::query()
                ->whereIn('key', $allowlist)
                ->orderBy('key')
                ->get();

        $filtered = McpRedactor::filterSettings($settings);

        return Response::json([
            'count' => count($filtered),
            'settings' => $filtered,
        ]);
    }
}
