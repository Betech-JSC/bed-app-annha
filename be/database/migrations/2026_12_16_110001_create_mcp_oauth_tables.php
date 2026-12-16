<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mcp_oauth_clients')) {
            Schema::create('mcp_oauth_clients', function (Blueprint $table) {
                $table->string('id', 80)->primary();
                $table->string('client_name', 150)->default('MCP Client');
                $table->json('redirect_uris');
                $table->json('grant_types');
                $table->json('response_types');
                $table->string('token_endpoint_auth_method', 40)->default('none');
                $table->string('client_secret_hash', 255)->nullable();
                $table->string('created_ip', 64)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('mcp_oauth_auth_codes')) {
            Schema::create('mcp_oauth_auth_codes', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('code_hash', 64)->unique();
                $table->string('client_id', 80)->index();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('redirect_uri', 500);
                $table->json('scopes');
                $table->string('code_challenge', 255);
                $table->string('code_challenge_method', 16)->default('S256');
                $table->string('resource', 500)->nullable();
                $table->timestamp('expires_at');
                $table->timestamp('consumed_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('mcp_oauth_refresh_tokens')) {
            Schema::create('mcp_oauth_refresh_tokens', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->string('token_hash', 64)->unique();
                $table->string('client_id', 80)->index();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedBigInteger('personal_access_token_id')->nullable()->index();
                $table->json('scopes');
                $table->timestamp('expires_at');
                $table->timestamp('revoked_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_oauth_refresh_tokens');
        Schema::dropIfExists('mcp_oauth_auth_codes');
        Schema::dropIfExists('mcp_oauth_clients');
    }
};
