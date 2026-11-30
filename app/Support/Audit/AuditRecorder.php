<?php

namespace App\Support\Audit;

use App\Models\AuditEntry;
use Illuminate\Database\Eloquent\Model;

/**
 * The single place that inserts audit rows. Failures are never caught: the
 * caller is inside the transaction of the change being recorded.
 */
final class AuditRecorder
{
    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    public static function record(Model $auditable, ?int $appId, string $event, array $old, array $new): AuditEntry
    {
        // A correction made through the API also records its external reference and, when completed, the evidence note.
        $extra = array_filter([
            'external_ref' => $auditable->getAttribute('external_ref'),
            'note' => $event === 'completed' ? $auditable->getAttribute('completion_note') : null,
        ], fn (mixed $value) => is_string($value) && $value !== '');
        if ($extra !== []) {
            $new === [] ? $old += $extra : $new += $extra;
        }

        $entry = new AuditEntry;
        // Not mass assignable on purpose: only this class decides who and where.
        $entry->forceFill([
            'auditable_type' => $auditable->getMorphClass(),
            'auditable_id' => $auditable->getKey(),
            'app_id' => $appId,
            'user_id' => AuditContext::actorId(),
            'event' => $event,
            'channel' => AuditContext::channel(),
            'actor_label' => AuditContext::actorLabel(),
            'old_values' => $old,
            'new_values' => $new,
        ])->save();

        return $entry;
    }
}
