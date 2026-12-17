<?php

declare(strict_types=1);

namespace App\Services\ZaloBot;

use App\Models\ZaloBotRule;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ZaloSkillImporterService
{
    private const ALLOWED_HOSTS = [
        'github.com',
        'raw.githubusercontent.com',
    ];

    private const TIMEOUT_SECONDS = 12;

    private const MAX_REDIRECTS = 2;

    private const MAX_BYTES = 32768;

    private const MAX_CHARS = 15000;

    /**
     * Fetch and parse a Skill Markdown file from a GitHub URL with strict SSRF protection.
     *
     * @return array{
     *     title: string,
     *     content: string,
     *     source_url: string,
     *     raw_url: string,
     *     scope: string,
     *     triggers: ?array<int, string>,
     *     tags: ?array<int, string>,
     *     max_chars: ?int
     * }
     */
    public function importFromGithubUrl(string $url): array
    {
        $sourceUrl = trim($url);
        $this->assertSafeGithubUrl($sourceUrl);

        $candidates = $this->resolveCandidateRawUrls($sourceUrl);
        $lastStatus = 0;

        foreach ($candidates as $candidateUrl) {
            $result = $this->fetchWithSafeRedirects($candidateUrl);

            if ($result['status'] === 404) {
                $lastStatus = 404;

                continue;
            }

            if ($result['status'] < 200 || $result['status'] >= 300) {
                throw new RuntimeException("Không thể tải skill từ GitHub (HTTP {$result['status']}).");
            }

            $body = $result['body'];
            if (strlen($body) > self::MAX_BYTES) {
                throw new RuntimeException('Nội dung skill vượt quá giới hạn 32KB (32.768 bytes).');
            }

            $content = trim($body);
            if ($content === '') {
                throw new RuntimeException('File skill từ GitHub đang trống.');
            }

            if (mb_strlen($content, 'UTF-8') > self::MAX_CHARS) {
                throw new RuntimeException('Nội dung skill vượt quá giới hạn 15.000 ký tự.');
            }

            $frontmatter = $this->parseFrontmatter($content);
            $title = $this->extractTitle($content, $result['final_url'], $frontmatter['name']);

            return [
                'title' => Str::limit($title, 160, ''),
                'content' => $content,
                'source_url' => $sourceUrl,
                'raw_url' => $result['final_url'],
                'scope' => $frontmatter['scope'],
                'triggers' => $frontmatter['triggers'],
                'tags' => $frontmatter['tags'],
                'max_chars' => $frontmatter['max_chars'],
            ];
        }

        if ($lastStatus === 404) {
            throw new RuntimeException('Không tìm thấy file skill (SKILL.md / README.md hoặc đường dẫn file) tại URL GitHub này (HTTP 404).');
        }

        throw new RuntimeException('Không thể tải skill từ URL GitHub đã cung cấp.');
    }

    /**
     * Import a skill from GitHub and create or update the corresponding ZaloBotRule record.
     */
    public function importAndPersist(string $url, ?int $createdBy = null, ?ZaloBotRule $existing = null): ZaloBotRule
    {
        $imported = $this->importFromGithubUrl($url);

        return $this->persistImportedRule($imported, $createdBy, $existing);
    }

    /**
     * Persist an imported skill payload (including routing metadata) into ZaloBotRule.
     *
     * @param  array{
     *     title: string,
     *     content: string,
     *     source_url: string,
     *     raw_url?: string,
     *     scope?: string,
     *     triggers?: ?array<int, string>,
     *     tags?: ?array<int, string>,
     *     max_chars?: ?int
     * }  $imported
     */
    public function persistImportedRule(array $imported, ?int $createdBy = null, ?ZaloBotRule $existing = null): ZaloBotRule
    {
        $target = $existing ?? ZaloBotRule::query()
            ->where('type', 'skill')
            ->where('source_url', $imported['source_url'])
            ->first();

        $routingAttributes = [
            'title' => Str::limit((string) $imported['title'], 160, ''),
            'content' => (string) $imported['content'],
            'scope' => $this->normalizeScope($imported['scope'] ?? null),
            'triggers' => $this->normalizeStringList($imported['triggers'] ?? null),
            'tags' => $this->normalizeStringList($imported['tags'] ?? null),
            'max_chars' => $this->normalizeMaxChars($imported['max_chars'] ?? null),
        ];

        if ($target instanceof ZaloBotRule) {
            $target->update(array_merge($routingAttributes, [
                'is_active' => true,
            ]));

            return $target;
        }

        return ZaloBotRule::query()->create(array_merge($routingAttributes, [
            'type' => 'skill',
            'source_url' => (string) $imported['source_url'],
            'is_active' => true,
            'priority' => 100,
            'created_by' => $createdBy,
        ]));
    }

    /**
     * Parse optional YAML frontmatter fields (`name`, `scope`, `triggers`, `tags`, `max_chars`).
     *
     * @return array{
     *     name: ?string,
     *     scope: string,
     *     triggers: ?array<int, string>,
     *     tags: ?array<int, string>,
     *     max_chars: ?int
     * }
     */
    public function parseFrontmatter(string $content): array
    {
        $defaults = [
            'name' => null,
            'scope' => 'always',
            'triggers' => null,
            'tags' => null,
            'max_chars' => null,
        ];

        if (! preg_match('/\A---\r?\n(.*?)\r?\n---(?:\r?\n|\z)/s', $content, $fmMatches)) {
            return $defaults;
        }

        $rawFields = $this->parseYamlFrontmatterBlock($fmMatches[1]);

        $name = isset($rawFields['name']) && is_string($rawFields['name'])
            ? trim($rawFields['name'], " \t\n\r\0\x0B\"'")
            : '';

        return [
            'name' => $name !== '' ? $name : null,
            'scope' => $this->normalizeScope($rawFields['scope'] ?? null),
            'triggers' => $this->normalizeStringList($rawFields['triggers'] ?? null),
            'tags' => $this->normalizeStringList($rawFields['tags'] ?? null),
            'max_chars' => $this->normalizeMaxChars($rawFields['max_chars'] ?? null),
        ];
    }

    /**
     * Validate that the URL is strictly HTTPS, has no credentials/port override, and targets allowed GitHub hosts.
     */
    private function assertSafeGithubUrl(string $url): void
    {
        if ($url === '') {
            throw new InvalidArgumentException('URL GitHub không được để trống.');
        }

        $parsed = parse_url($url);
        if (! is_array($parsed)) {
            throw new InvalidArgumentException('URL không hợp lệ.');
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? ''));
        if ($scheme !== 'https') {
            throw new InvalidArgumentException('Chỉ chấp nhận URL HTTPS từ github.com hoặc raw.githubusercontent.com.');
        }

        if (isset($parsed['user']) || isset($parsed['pass']) || isset($parsed['port'])) {
            throw new InvalidArgumentException('URL không được chứa thông tin đăng nhập hoặc cổng tùy chỉnh.');
        }

        $host = strtolower((string) ($parsed['host'] ?? ''));
        if (! in_array($host, self::ALLOWED_HOSTS, true)) {
            throw new InvalidArgumentException('Chỉ cho phép nhập skill từ github.com hoặc raw.githubusercontent.com.');
        }

        $path = (string) ($parsed['path'] ?? '');
        if (str_contains($path, '..')) {
            throw new InvalidArgumentException('Đường dẫn URL không hợp lệ.');
        }
    }

    /**
     * Convert a GitHub web or raw URL into one or more raw.githubusercontent.com candidate URLs.
     *
     * @return array<int, string>
     */
    private function resolveCandidateRawUrls(string $url): array
    {
        $parsed = parse_url($url);
        $host = strtolower((string) ($parsed['host'] ?? ''));
        $path = trim((string) ($parsed['path'] ?? ''), '/');

        if ($host === 'raw.githubusercontent.com') {
            $segments = $path !== '' ? explode('/', $path) : [];
            if (count($segments) < 4) {
                throw new InvalidArgumentException('URL raw.githubusercontent.com không đầy đủ đường dẫn file.');
            }

            return [$url];
        }

        // Host is github.com
        $segments = $path !== '' ? explode('/', $path) : [];
        if (count($segments) < 2) {
            throw new InvalidArgumentException('URL GitHub cần có tối thiểu {owner}/{repo}.');
        }

        $owner = $segments[0];
        $repo = preg_replace('/\.git$/i', '', $segments[1]) ?? $segments[1];

        // Case 1: https://github.com/{owner}/{repo}/blob/{branch}/{path...}
        if (($segments[2] ?? null) === 'blob' && count($segments) >= 5) {
            $branch = $segments[3];
            $filePath = implode('/', array_slice($segments, 4));

            return ["https://raw.githubusercontent.com/{$owner}/{$repo}/{$branch}/{$filePath}"];
        }

        // Case 2: https://github.com/{owner}/{repo}/tree/{branch}[/{path...}]
        if (($segments[2] ?? null) === 'tree' && count($segments) >= 4) {
            $branch = $segments[3];
            $subPath = count($segments) > 4 ? implode('/', array_slice($segments, 4)) : '';
            $base = $subPath !== ''
                ? "https://raw.githubusercontent.com/{$owner}/{$repo}/{$branch}/{$subPath}"
                : "https://raw.githubusercontent.com/{$owner}/{$repo}/{$branch}";

            return [
                "{$base}/SKILL.md",
                "{$base}/README.md",
            ];
        }

        // Case 3: https://github.com/{owner}/{repo}
        if (count($segments) === 2) {
            return [
                "https://raw.githubusercontent.com/{$owner}/{$repo}/main/SKILL.md",
                "https://raw.githubusercontent.com/{$owner}/{$repo}/main/README.md",
                "https://raw.githubusercontent.com/{$owner}/{$repo}/master/SKILL.md",
                "https://raw.githubusercontent.com/{$owner}/{$repo}/master/README.md",
            ];
        }

        throw new InvalidArgumentException('Định dạng URL GitHub không được hỗ trợ. Hãy dùng link repo, /tree/... hoặc /blob/....');
    }

    /**
     * Fetch URL with redirects disabled at Guzzle level, manually validating each redirect hop (max 2).
     *
     * @return array{status: int, body: string, final_url: string}
     */
    private function fetchWithSafeRedirects(string $url): array
    {
        $currentUrl = $url;

        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $this->assertSafeGithubUrl($currentUrl);

            try {
                /** @var Response $response */
                $response = Http::timeout(self::TIMEOUT_SECONDS)
                    ->withOptions(['allow_redirects' => false])
                    ->get($currentUrl);
            } catch (Throwable $e) {
                throw new RuntimeException('Lỗi kết nối khi tải skill từ GitHub: '.$e->getMessage(), 0, $e);
            }

            $status = $response->status();

            if (in_array($status, [301, 302, 303, 307, 308], true)) {
                if ($hop >= self::MAX_REDIRECTS) {
                    throw new RuntimeException('Quá nhiều chuyển hướng (redirect) khi tải skill từ GitHub.');
                }

                $location = trim((string) $response->header('Location'));
                if ($location === '') {
                    throw new RuntimeException('Phản hồi chuyển hướng từ GitHub thiếu header Location.');
                }

                $currentUrl = $this->resolveRedirectUrl($currentUrl, $location);

                continue;
            }

            return [
                'status' => $status,
                'body' => $response->body(),
                'final_url' => $currentUrl,
            ];
        }

        throw new RuntimeException('Không thể tải skill sau khi theo dõi chuyển hướng.');
    }

    private function resolveRedirectUrl(string $baseUrl, string $location): string
    {
        if (str_starts_with($location, 'https://') || str_starts_with($location, 'http://')) {
            return $location;
        }

        $parsed = parse_url($baseUrl);
        $scheme = (string) ($parsed['scheme'] ?? 'https');
        $host = (string) ($parsed['host'] ?? '');

        if (str_starts_with($location, '/')) {
            return "{$scheme}://{$host}{$location}";
        }

        $basePath = dirname((string) ($parsed['path'] ?? '/'));

        return "{$scheme}://{$host}".rtrim($basePath, '/').'/'.$location;
    }

    private function extractTitle(string $content, string $rawUrl, ?string $frontmatterName = null): string
    {
        // 1. YAML frontmatter `name:`
        if ($frontmatterName !== null && trim($frontmatterName) !== '') {
            return trim($frontmatterName);
        }

        if (preg_match('/\A---\r?\n(.*?)\r?\n---(?:\r?\n|\z)/s', $content, $fmMatches)) {
            if (preg_match('/^\s*name\s*:\s*(.+?)\s*$/mi', $fmMatches[1], $nameMatches)) {
                $name = trim($nameMatches[1], " \t\n\r\0\x0B\"'");
                if ($name !== '') {
                    return $name;
                }
            }
        }

        // 2. First Markdown `# Heading`
        if (preg_match('/^#\s+(.+?)\s*$/m', $content, $h1Matches)) {
            $heading = trim($h1Matches[1]);
            if ($heading !== '') {
                return $heading;
            }
        }

        // 3. Filename without `.md`
        $path = (string) (parse_url($rawUrl, PHP_URL_PATH) ?? '');
        $basename = basename($path);
        $withoutExt = preg_replace('/\.md$/i', '', $basename) ?? $basename;
        $withoutExt = trim($withoutExt);

        return $withoutExt !== '' ? $withoutExt : 'GitHub Skill';
    }

    /**
     * Lightweight YAML frontmatter key/value & list parser (supports scalars, inline [a, b], CSV, and `- item` lists).
     *
     * @return array<string, string|array<int, string>>
     */
    private function parseYamlFrontmatterBlock(string $block): array
    {
        $fields = [];
        $lines = preg_split('/\r?\n/', $block) ?: [];
        $currentListKey = null;

        foreach ($lines as $rawLine) {
            $trimmed = trim($rawLine);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }

            if ($currentListKey !== null && preg_match('/^\s*-\s+(.+?)\s*$/', $rawLine, $itemMatch)) {
                $item = trim($itemMatch[1], " \t\n\r\0\x0B\"'");
                if ($item !== '') {
                    $fields[$currentListKey][] = $item;
                }

                continue;
            }

            $currentListKey = null;

            if (! preg_match('/^\s*([a-zA-Z0-9_-]+)\s*:\s*(.*)$/', $rawLine, $kvMatch)) {
                continue;
            }

            $key = strtolower(trim($kvMatch[1]));
            $rawValue = trim($kvMatch[2]);

            if ($rawValue === '') {
                $fields[$key] = [];
                $currentListKey = $key;

                continue;
            }

            if (str_starts_with($rawValue, '[') && str_ends_with($rawValue, ']')) {
                $inner = trim(substr($rawValue, 1, -1));
                $fields[$key] = $this->splitCsvOrInlineList($inner);

                continue;
            }

            $fields[$key] = trim($rawValue, " \t\n\r\0\x0B\"'");
        }

        return $fields;
    }

    /**
     * @return array<int, string>
     */
    private function splitCsvOrInlineList(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }

        $parts = str_getcsv($raw, ',', '"', '\\');
        $result = [];

        foreach ($parts as $part) {
            if (! is_string($part)) {
                continue;
            }
            $cleaned = trim($part, " \t\n\r\0\x0B\"'");
            if ($cleaned !== '') {
                $result[] = $cleaned;
            }
        }

        return array_values(array_unique($result));
    }

    private function normalizeScope(mixed $raw): string
    {
        if (! is_string($raw)) {
            return 'always';
        }

        $normalized = strtolower(trim($raw, " \t\n\r\0\x0B\"'"));

        return in_array($normalized, ['always', 'on_demand'], true) ? $normalized : 'always';
    }

    /**
     * @return ?array<int, string>
     */
    private function normalizeStringList(mixed $raw): ?array
    {
        if ($raw === null) {
            return null;
        }

        $items = [];

        if (is_string($raw)) {
            $trimmed = trim($raw);
            if (str_starts_with($trimmed, '[') && str_ends_with($trimmed, ']')) {
                $items = $this->splitCsvOrInlineList(substr($trimmed, 1, -1));
            } else {
                $items = $this->splitCsvOrInlineList($trimmed);
            }
        } elseif (is_array($raw)) {
            foreach ($raw as $entry) {
                if (! is_scalar($entry)) {
                    continue;
                }
                $cleaned = trim((string) $entry, " \t\n\r\0\x0B\"'");
                if ($cleaned !== '') {
                    $items[] = $cleaned;
                }
            }
            $items = array_values(array_unique($items));
        }

        return $items !== [] ? $items : null;
    }

    private function normalizeMaxChars(mixed $raw): ?int
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }

        if (is_string($raw)) {
            $trimmed = trim($raw, " \t\n\r\0\x0B\"'");
            if ($trimmed !== '' && ctype_digit($trimmed)) {
                $intVal = (int) $trimmed;

                return $intVal > 0 ? $intVal : null;
            }
        }

        return null;
    }
}
