<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `one_pending_per_role` was unique on (user, role, status), which allowed one pending
 * request — but also only one rejected one. A vendor turned down twice made the second
 * rejection fail with a duplicate-key error. "One pending at a time" is already checked
 * where a request is made (User\V2\UserRoleRequestController::store), so a plain index
 * keeps the lookups fast without blocking history.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('user_role_requests', function (Blueprint $table) {
            // user_id's foreign key leans on the unique index; give it its own first
            $table->index(['user_id', 'role_id', 'status'], 'role_requests_by_user_role_status');
        });

        Schema::table('user_role_requests', function (Blueprint $table) {
            $table->dropUnique('one_pending_per_role');
        });
    }

    public function down(): void
    {
        Schema::table('user_role_requests', function (Blueprint $table) {
            $table->unique(['user_id', 'role_id', 'status'], 'one_pending_per_role');
        });

        Schema::table('user_role_requests', function (Blueprint $table) {
            $table->dropIndex('role_requests_by_user_role_status');
        });
    }
};
