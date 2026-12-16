<?php

declare(strict_types=1);

namespace App\Mcp\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class McpForbiddenException extends HttpException
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        string $message = 'MCP Forbidden',
        ?Throwable $previous = null,
        array $headers = [],
        int $code = 403
    ) {
        parent::__construct(403, $message, $previous, $headers, $code);
    }
}
