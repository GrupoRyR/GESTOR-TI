<?php

use App\Support\Hardening\AuditTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/*
 * Database-level append-only protection of audit_log (T10a): BEFORE UPDATE and BEFORE DELETE triggers that abort.
 *
 * This migration must NEVER block a deploy. Shared hosting often lacks the TRIGGER privilege, or runs with binary
 * logging that demands SUPER (MariaDB error 1419). Any failure here is logged as a warning and the migration still
 * succeeds; `php artisan app:preflight` reports whether the triggers exist, and running `php artisan migrate:refresh
 * --path=...` is not needed: `php artisan tinker` -> `app(App\Support\Hardening\AuditTriggers::class)->install()` retries
 * after the privilege is granted. Idempotent: the triggers are dropped before they are created. Other drivers are skipped.
 * The statements and the limits live in App\Support\Hardening\AuditTriggers.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            app(AuditTriggers::class)->install();
        } catch (Throwable $e) {
            Log::warning('audit_log append-only triggers were NOT created; the table is still protected by the model only. Grant the TRIGGER privilege (and on a binary-logging server log_bin_trust_function_creators) and run the installer again.', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function down(): void
    {
        try {
            app(AuditTriggers::class)->drop();
        } catch (Throwable $e) {
            Log::warning('audit_log append-only triggers could not be dropped.', ['exception' => $e::class, 'message' => $e->getMessage()]);
        }
    }
};
