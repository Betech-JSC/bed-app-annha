<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Models\ActivityLog;
use App\Services\ActivityLogService;
use Illuminate\Support\Facades\Auth;

class McpAuditLogger
{
    /**
     * Record an MCP tool invocation in activity_logs with log_type='mcp_audit'
     * and recursively redacted arguments.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    public static function record(
        McpContext $ctx,
        string $toolName,
        mixed $subject,
        array $arguments = [],
        ?array $oldValues = null,
        ?array $newValues = null,
        ?string $description = null,
        ?int $projectId = null
    ): ?ActivityLog {
        Auth::setUser($ctx->user);

        $action = str_starts_with($toolName, 'mcp:') ? $toolName : "mcp:{$toolName}";
        $redactedArgs = McpRedactor::redactArguments($arguments);

        $payload = array_merge($newValues ?? [], [
            '_mcp' => [
                'transport' => $ctx->transport,
                'token_id' => $ctx->tokenId,
                'arguments' => $redactedArgs,
            ],
        ]);

        return ActivityLogService::log(
            action: $action,
            subject: $subject,
            oldValues: $oldValues,
            newValues: $payload,
            description: $description,
            logType: 'mcp_audit',
            projectId: $projectId,
        );
    }
}
