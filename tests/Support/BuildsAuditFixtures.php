<?php

namespace Tests\Support;

use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\NotificationRecipient;
use App\Models\TrackedApp;
use App\Models\User;

/**
 * Builds audit_log rows directly, with the ids, times and actors a test needs, without going
 * through the observers (creating an app through the factory also writes audit rows and, when
 * recipients exist, outbox rows: these helpers keep the fixtures exact).
 */
trait BuildsAuditFixtures
{
    /**
     * An app that exists, created without events so it leaves no audit row.
     */
    protected function quietApp(string $code, string $name = 'Una app'): TrackedApp
    {
        return TrackedApp::withoutEvents(fn () => TrackedApp::factory()->create(['code' => $code, 'name' => $name]));
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    protected function audit(int $appId, string $event, array $old = [], array $new = [], ?User $actor = null, ?string $at = null, ?int $id = null): AuditEntry
    {
        $attributes = [
            'auditable_type' => (new TrackedApp)->getMorphClass(),
            'auditable_id' => $appId,
            'app_id' => $appId,
            'user_id' => $actor?->id,
            'event' => $event,
            'channel' => 'web',
            'old_values' => $old,
            'new_values' => $new,
            'created_at' => $at ?? now()->subHour(),
        ];

        if ($id !== null) {
            $attributes['id'] = $id;
        }

        return AuditEntry::factory()->create($attributes);
    }

    protected function auditComment(int $appId, string $body, ?User $actor = null, ?string $at = null): AuditEntry
    {
        return AuditEntry::factory()->create([
            'auditable_type' => (new Comment)->getMorphClass(),
            'auditable_id' => 1,
            'app_id' => $appId,
            'user_id' => $actor?->id,
            'event' => 'created',
            'channel' => 'web',
            'old_values' => [],
            'new_values' => ['comment_id' => 1, 'kind' => 'comment', 'body' => $body],
            'created_at' => $at ?? now()->subHour(),
        ]);
    }

    protected function digestRecipients(string ...$emails): void
    {
        foreach ($emails as $email) {
            NotificationRecipient::factory()->create(['email' => $email, 'kind' => NotificationRecipient::KIND_DAILY_DIGEST, 'active' => true]);
        }
    }
}
