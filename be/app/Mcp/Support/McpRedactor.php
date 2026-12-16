<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

class McpRedactor
{
    public const REDACTED_PLACEHOLDER = '[REDACTED]';

    /**
     * Determine whether a Setting key is safe to expose via MCP.
     * Blocklist patterns always take precedence over the public allowlist.
     */
    public static function isSettingAllowed(string $key): bool
    {
        $normalized = strtolower(trim($key));

        if ($normalized === '' || self::matchesSensitiveKey($normalized)) {
            return false;
        }

        /** @var array<int, string> $allowlist */
        $allowlist = config('mcp.public_setting_allowlist', []);

        return in_array($key, $allowlist, true);
    }

    /**
     * Filter Settings (Eloquent collection, array of Setting models, or key=>value map)
     * using the strict allowlist + blocklist policy.
     *
     * @param  iterable<int|string, mixed>  $settings
     * @return array<int|string, mixed>
     */
    public static function filterSettings(iterable $settings): array
    {
        $filtered = [];

        foreach ($settings as $key => $item) {
            if ($item instanceof Setting) {
                $settingKey = (string) $item->key;
                if (! self::isSettingAllowed($settingKey)) {
                    continue;
                }

                $filtered[] = [
                    'key' => $settingKey,
                    'value' => $item->typed_value,
                    'type' => $item->type,
                    'description' => $item->description,
                ];
            } elseif (is_string($key)) {
                if (! self::isSettingAllowed($key)) {
                    continue;
                }

                $filtered[$key] = $item;
            }
        }

        return $filtered;
    }

    /**
     * Strip sensitive PII and secret fields from a User model or user array.
     *
     * @param  User|array<string, mixed>  $user
     * @return array<string, mixed>
     */
    public static function redactUser(User|array $user): array
    {
        $data = $user instanceof User ? $user->toArray() : $user;

        /** @var array<int, string> $redactedFields */
        $redactedFields = config('mcp.redacted_user_fields', [
            'password',
            'remember_token',
            'fcm_token',
            'kyc_documents',
            'provider_id',
        ]);

        return Arr::except($data, $redactedFields);
    }

    /**
     * Recursively redact sensitive keys in tool arguments before writing to activity_logs.
     *
     * @param  array<int|string, mixed>  $arguments
     * @return array<int|string, mixed>
     */
    public static function redactArguments(array $arguments): array
    {
        $result = [];

        foreach ($arguments as $key => $value) {
            if (is_string($key) && self::isSensitiveArgumentKey($key)) {
                $result[$key] = self::REDACTED_PLACEHOLDER;

                continue;
            }

            if (is_array($value)) {
                $result[$key] = self::redactArguments($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    protected static function isSensitiveArgumentKey(string $key): bool
    {
        $normalized = strtolower(trim($key));

        /** @var array<int, string> $userFields */
        $userFields = config('mcp.redacted_user_fields', []);
        foreach ($userFields as $field) {
            if ($normalized === strtolower($field)) {
                return true;
            }
        }

        return self::matchesSensitiveKey($normalized);
    }

    protected static function matchesSensitiveKey(string $normalizedKey): bool
    {
        /** @var array<int, string> $patterns */
        $patterns = config('mcp.redacted_setting_patterns', [
            '*key*',
            '*secret*',
            '*token*',
            '*password*',
            '*credential*',
            '*private*',
            '*webhook*',
            '*smtp*',
            '*auth*',
        ]);

        foreach ($patterns as $pattern) {
            if (Str::is(strtolower($pattern), $normalizedKey)) {
                return true;
            }
        }

        return false;
    }
}
