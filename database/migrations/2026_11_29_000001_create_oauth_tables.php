<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Passport's OAuth tables, created only where the application has not created them already (a project that publishes
 * Passport's own migrations keeps its tables; the next migration adds what the connector needs).
 *
 * Laravel records this migration as run whether or not it created anything, and calls `down()` on rollback. The tables of an
 * application that used Passport before are not this migration's to drop, so what it creates is written down in
 * `ai_connector_owned_tables`, and `down()` drops exactly that.
 */
return new class extends Migration {
    private const string OWNERSHIP = 'ai_connector_owned_tables';

    private const array TABLES = ['oauth_auth_codes', 'oauth_access_tokens', 'oauth_refresh_tokens', 'oauth_clients'];

    public function up(): void {
        if ( ! Schema::hasTable(self::OWNERSHIP)) {
            Schema::create(self::OWNERSHIP, static function (Blueprint $table): void {
                $table->string('table_name')->primary();
            });
        }

        $created = [];

        if ( ! Schema::hasTable('oauth_auth_codes')) {
            Schema::create('oauth_auth_codes', static function (Blueprint $table): void {
                $table->char('id', 80)->primary();
                $table->foreignId('user_id')->index();
                $table->foreignUuid('client_id');
                $table->text('scopes')->nullable();
                $table->boolean('revoked');
                $table->dateTime('expires_at')->nullable();
            });
            $created[] = 'oauth_auth_codes';
        }

        if ( ! Schema::hasTable('oauth_access_tokens')) {
            Schema::create('oauth_access_tokens', static function (Blueprint $table): void {
                $table->char('id', 80)->primary();
                $table->foreignId('user_id')->nullable()->index();
                $table->foreignUuid('client_id');
                $table->string('name')->nullable();
                $table->text('scopes')->nullable();
                $table->boolean('revoked');
                $table->timestamps();
                $table->dateTime('expires_at')->nullable();
            });
            $created[] = 'oauth_access_tokens';
        }

        if ( ! Schema::hasTable('oauth_refresh_tokens')) {
            Schema::create('oauth_refresh_tokens', static function (Blueprint $table): void {
                $table->char('id', 80)->primary();
                $table->char('access_token_id', 80)->index();
                $table->boolean('revoked');
                $table->dateTime('expires_at')->nullable();
            });
            $created[] = 'oauth_refresh_tokens';
        }

        if ( ! Schema::hasTable('oauth_clients')) {
            Schema::create('oauth_clients', static function (Blueprint $table): void {
                $table->uuid('id')->primary();
                $table->nullableMorphs('owner');
                $table->string('name');
                $table->string('secret')->nullable();
                $table->string('provider')->nullable();
                $table->text('redirect_uris');
                $table->text('grant_types');
                $table->boolean('revoked');
                $table->timestamps();
            });
            $created[] = 'oauth_clients';
        }

        if ($created !== []) {
            DB::connection($this->getConnection())->table(self::OWNERSHIP)->insert(array_map(
                static fn (string $table): array => ['table_name' => $table],
                $created,
            ));
        }
    }

    public function down(): void {
        if ( ! Schema::hasTable(self::OWNERSHIP)) {
            return;
        }

        $owned = DB::connection($this->getConnection())->table(self::OWNERSHIP)->pluck('table_name')->all();

        foreach (self::TABLES as $table) {
            if (in_array($table, $owned, true)) {
                Schema::dropIfExists($table);
            }
        }

        Schema::dropIfExists(self::OWNERSHIP);
    }

    public function getConnection(): ?string {
        $connection = config('passport.connection');

        return is_string($connection) ? $connection : null;
    }
};
