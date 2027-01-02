<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When the connection a refresh token belongs to was approved. Every renewed token takes it over from the one it replaces, so the
 * lifetime of the whole connection can be limited. A token of before this column has none: its connection counts from its next
 * renewal.
 */
return new class extends Migration {
    public function up(): void {
        if ( ! Schema::hasColumn('oauth_refresh_tokens', 'connected_at')) {
            Schema::table('oauth_refresh_tokens', static function (Blueprint $table): void {
                $table->dateTime('connected_at')->nullable();
            });
        }
    }

    public function down(): void {
        if (Schema::hasColumn('oauth_refresh_tokens', 'connected_at')) {
            Schema::table('oauth_refresh_tokens', static function (Blueprint $table): void {
                $table->dropColumn('connected_at');
            });
        }
    }

    public function getConnection(): ?string {
        $connection = config('passport.connection');

        return is_string($connection) ? $connection : null;
    }
};
