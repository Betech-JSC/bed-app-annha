<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ZaloBot\ZaloChartGeneratorService;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ZaloBotChartController extends Controller
{
    public function __construct(
        private readonly ZaloChartGeneratorService $chartGenerator
    ) {
    }

    public function __invoke(string $uuid): BinaryFileResponse
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $uuid) !== 1) {
            abort(404);
        }

        $path = $this->chartGenerator->storageDirectory().DIRECTORY_SEPARATOR.$uuid.'.png';
        if (! is_file($path)) {
            abort(404);
        }

        $response = response()->file($path, [
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
        ]);
        $response->setPrivate();
        $response->setMaxAge(3600);

        return $response;
    }
}
