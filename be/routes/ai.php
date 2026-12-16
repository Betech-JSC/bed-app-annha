<?php

use App\Http\Middleware\McpEnabledMiddleware;
use App\Mcp\Middleware\EnsureMcpTokenAbility;
use App\Mcp\Servers\ErpMcpServer;
use Laravel\Mcp\Facades\Mcp;

Mcp::local('bed-crm', ErpMcpServer::class);

Mcp::web('/mcp', ErpMcpServer::class)->middleware([
    McpEnabledMiddleware::class,
    'auth:sanctum',
    EnsureMcpTokenAbility::class,
    'throttle:mcp',
]);
