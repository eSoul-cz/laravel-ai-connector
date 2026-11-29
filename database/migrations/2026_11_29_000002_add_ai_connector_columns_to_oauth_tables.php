<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the connector adds to Passport's tables: the resource a token is bound to, and how a client came to be (registered
 * dynamically or described by a metadata document), its metadata URL and when it last got a token.
 */
return new class extends Migration {
    public function up(): void {
        if ( ! Schema::hasColumn('oauth_access_tokens', 'resource')) {
            Schema::table('oauth_access_tokens', static function (Blueprint $table): void {
                $table->string('resource', 2048)->nullable();
            });
        }

        if ( ! Schema::hasColumn('oauth_clients', 'registration')) {
            Schema::table('oauth_clients', static function (Blueprint $table): void {
                $table->string('registration', 8)->nullable();
            });
        }

        if ( ! Schema::hasColumn('oauth_clients', 'metadata_url')) {
            Schema::table('oauth_clients', static function (Blueprint $table): void {
                $table->string('metadata_url')->nullable()->unique('oauth_clients_metadata_url_unique');
            });
        }

        if ( ! Schema::hasColumn('oauth_clients', 'last_used_at')) {
            Schema::table('oauth_clients', static function (Blueprint $table): void {
                $table->dateTime('last_used_at')->nullable();
            });
        }
    }

    public function down(): void {
        Schema::table('oauth_clients', static function (Blueprint $table): void {
            $table->dropUnique('oauth_clients_metadata_url_unique');
            $table->dropColumn(['registration', 'metadata_url', 'last_used_at']);
        });

        Schema::table('oauth_access_tokens', static function (Blueprint $table): void {
            $table->dropColumn('resource');
        });
    }

    public function getConnection(): ?string {
        $connection = config('passport.connection');

        return is_string($connection) ? $connection : null;
    }
};
