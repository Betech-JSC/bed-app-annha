<?php

declare(strict_types=1);

namespace App\Mcp\Support;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class McpFieldWhitelist
{
    /**
     * Validate input against Laravel validation rules and strictly filter the result
     * to only explicitly whitelisted fields (protecting against global Model::unguard()).
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     * @param  array<int, string>  $allowedFields
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function validateAndFilter(
        array $input,
        array $rules,
        array $allowedFields,
        bool $rejectDisallowed = false
    ): array {
        if ($rejectDisallowed) {
            $disallowed = array_diff(array_keys($input), $allowedFields);

            if ($disallowed !== []) {
                $errors = [];
                foreach ($disallowed as $field) {
                    $errors[(string) $field] = ["Trường '{$field}' không được phép gán qua MCP."];
                }

                throw ValidationException::withMessages($errors);
            }
        }

        $safeInput = Arr::only($input, $allowedFields);
        $safeRules = Arr::only($rules, $allowedFields);

        $validated = Validator::make($safeInput, $safeRules)->validate();

        return Arr::only($validated, $allowedFields);
    }
}
