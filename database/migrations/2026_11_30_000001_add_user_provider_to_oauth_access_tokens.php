<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The auth provider of the user a token was issued for. A token holds only the user's id, so two providers (customers and staff,
 * each with an id 5) could not be told apart; the guard refuses a token whose provider is not its own. A token from before this
 * column (null) is taken as it was: it was always looked up in the guard's provider.
 */
return new class extends Migration {
    public function up(): void {
        if ( ! Schema::hasColumn('oauth_access_tokens', 'user_provider')) {
            Schema::table('oauth_access_tokens', static function (Blueprint $table): void {
                $table->string('user_provider', 64)->nullable();
            });
        }
    }

    public function down(): void {
        if (Schema::hasColumn('oauth_access_tokens', 'user_provider')) {
            Schema::table('oauth_access_tokens', static function (Blueprint $table): void {
                $table->dropColumn('user_provider');
            });
        }
    }

    public function getConnection(): ?string {
        $connection = config('passport.connection');

        return is_string($connection) ? $connection : null;
    }
};
