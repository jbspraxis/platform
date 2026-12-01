<?php

namespace App\Models\Demos;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One opening of a demo link, as the gate reported it (docs/DEMO_LINKS.md): when, from which IP address, on what
 * device. Kept 90 days, then pruned by demos:prune.
 */
class DemoVisit extends Model
{
    use HasUuids;

    protected $table = 'demo_visits';

    protected $guarded = ['id'];

    public $timestamps = false;

    protected $casts = ['created_at' => 'datetime'];

    public function link(): BelongsTo
    {
        return $this->belongsTo(DemoLink::class, 'demo_link_id');
    }
}
