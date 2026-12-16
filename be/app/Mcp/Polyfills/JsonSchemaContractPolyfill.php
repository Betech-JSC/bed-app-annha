<?php

declare(strict_types=1);

namespace Illuminate\Contracts\JsonSchema;

use Closure;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\ArrayType;
use Illuminate\JsonSchema\Types\BooleanType;
use Illuminate\JsonSchema\Types\IntegerType;
use Illuminate\JsonSchema\Types\NumberType;
use Illuminate\JsonSchema\Types\ObjectType;
use Illuminate\JsonSchema\Types\StringType;
use Illuminate\JsonSchema\Types\Type;

if (! interface_exists(JsonSchema::class)) {
    /**
     * Polyfill for Laravel 12's Illuminate\Contracts\JsonSchema\JsonSchema contract
     * required by laravel/mcp v0.4.1 + illuminate/json-schema on Laravel 11.
     */
    interface JsonSchema
    {
        /**
         * Create a new object schema instance.
         *
         * @param  (Closure(JsonSchemaTypeFactory): array<string, Type>)|array<string, Type>  $properties
         */
        public function object(Closure|array $properties = []): ObjectType;

        /**
         * Create a new array property instance.
         */
        public function array(): ArrayType;

        /**
         * Create a new string property instance.
         */
        public function string(): StringType;

        /**
         * Create a new integer property instance.
         */
        public function integer(): IntegerType;

        /**
         * Create a new number property instance.
         */
        public function number(): NumberType;

        /**
         * Create a new boolean property instance.
         */
        public function boolean(): BooleanType;
    }
}
