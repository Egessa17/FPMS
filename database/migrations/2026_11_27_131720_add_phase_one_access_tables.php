<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->string('username', 80)->nullable()->unique();
            $table->string('status', 20)->default('active');
            $table->boolean('must_change_password')->default(true);
            $table->timestampTz('temporary_password_expires_at')->nullable();
            $table->unsignedInteger('credential_version')->default(1);
            $table->unsignedInteger('login_failures')->default(0);
            $table->unsignedInteger('otp_failures')->default(0);
            $table->timestampTz('locked_until')->nullable();
            $table->timestampTz('last_login_at')->nullable();
        });
        DB::statement('CREATE UNIQUE INDEX users_email_case_insensitive ON users (lower(email))');
        Schema::create('access_challenges', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('secret_hash', 64);
            $table->string('purpose', 20);
            $table->unsignedInteger('credential_version');
            $table->string('otp_hash')->nullable();
            $table->text('pending_email')->nullable();
            $table->string('pending_password')->nullable();
            $table->timestampTz('expires_at');
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('verified_at')->nullable();
            $table->timestampTz('consumed_at')->nullable();
            $table->timestampsTz();
            $table->index(['user_id', 'consumed_at']);
        });
        Schema::create('email_change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->text('old_email');
            $table->text('new_email');
            $table->text('reason');
            $table->text('decision_reason')->nullable();
            $table->unsignedInteger('credential_version');
            $table->string('status', 20)->default('pending');
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();
        });
        DB::statement("CREATE UNIQUE INDEX email_change_one_pending ON email_change_requests (user_id) WHERE status = 'pending'");
        foreach (['access_challenges', 'email_change_requests'] as $table) {
            DB::statement('ALTER TABLE "'.$table.'" ENABLE ROW LEVEL SECURITY');
            foreach (['anon', 'authenticated'] as $role) {
                if (DB::selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role])) {
                    DB::statement('REVOKE ALL ON TABLE "'.$table.'" FROM "'.$role.'"');
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('email_change_requests');
        Schema::dropIfExists('access_challenges');
        DB::statement('DROP INDEX IF EXISTS users_email_case_insensitive');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['username', 'status', 'must_change_password', 'temporary_password_expires_at',
                'credential_version', 'login_failures', 'otp_failures', 'locked_until', 'last_login_at']);
        });
    }
};
