<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keycloak's stable id ("sub") for the account; the user is found by it on
 * every later Keycloak login, whatever happens to username or e-mail.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('keycloak_sub', 64)->nullable()->unique()->after('ldap_guid');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropUnique(['keycloak_sub']);
            $table->dropColumn('keycloak_sub');
        });
    }
};
