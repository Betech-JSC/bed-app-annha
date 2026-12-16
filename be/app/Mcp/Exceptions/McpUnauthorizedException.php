<?php

declare(strict_types=1);

namespace App\Mcp\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class McpUnauthorizedException extends HttpException
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        string $message = 'MCP Unauthorized',
        ?Throwable $previous = null,
        array $headers = [],
        int $code = 401
    ) {
        parent::__construct(401, $message, $previous, $headers, $code);
    }
}
