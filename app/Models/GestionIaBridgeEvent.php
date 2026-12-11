<?php

namespace App\Models;

use Database\Factories\GestionIaBridgeEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * One change the hub's bridges care about (contract 1.5): its type and when it happened, nothing else. Written only by
 * App\Support\GestionIa\BridgeEvents, inside the change's own transaction; never updated; deleted only by the pruning.
 * The id is the cursor of `GET /api/v1/gestion-ia/bridge/changes`.
 */
class GestionIaBridgeEvent extends Model
{
    /** @use HasFactory<GestionIaBridgeEventFactory> */
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'gestion_ia_bridge_events';

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'created_at' => 'datetime',
        ];
    }
}
