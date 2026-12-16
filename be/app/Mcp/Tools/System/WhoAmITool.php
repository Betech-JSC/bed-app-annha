<?php

declare(strict_types=1);

namespace App\Mcp\Tools\System;

use App\Mcp\Exceptions\McpForbiddenException;
use App\Mcp\Exceptions\McpUnauthorizedException;
use App\Mcp\Support\McpAuthorizer;
use App\Mcp\Support\McpContext;
use App\Mcp\Support\McpRedactor;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class WhoAmITool extends Tool
{
    protected string $name = 'mcp_whoami';

    protected string $title = 'MCP WhoAmI';

    protected string $description = 'Trả về thông tin actor MCP đã redact (loại bỏ PII/secrets), transport hiện tại, token abilities, feature flags và danh sách quyền global.';

    public function handle(Request $request, McpAuthorizer $authorizer): Response
    {
        try {
            $ctx = McpContext::resolve();
            $authorizer->authorize($ctx, 'mcp:read');
        } catch (McpUnauthorizedException|McpForbiddenException $e) {
            return Response::error($e->getMessage());
        }

        return Response::json([
            'actor' => McpRedactor::redactUser($ctx->user),
            'transport' => $ctx->transport,
            'token_id' => $ctx->tokenId,
            'token_abilities' => $ctx->abilities,
            'flags' => [
                'enabled' => (bool) config('mcp.enabled', false),
                'allow_write' => (bool) config('mcp.allow_write', false),
                'allow_approve' => (bool) config('mcp.allow_approve', false),
            ],
            'is_super_admin' => $ctx->user->isSuperAdmin(),
            'permissions' => $ctx->user->getPermissionsArray(),
        ]);
    }
}
