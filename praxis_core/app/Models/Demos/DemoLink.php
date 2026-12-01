<?php

namespace App\Models\Demos;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One personal demo link (docs/DEMO_LINKS.md). The rules live in App\Support\Demos\DemoLinks; this is the row
 * and what it is worth right now.
 */
class DemoLink extends Model
{
    use HasUuids;

    public const ACTIVE = 'active';

    public const STOPPED = 'stopped';

    public const EXPIRED = 'expired';

    protected $table = 'demo_links';

    protected $guarded = ['id'];

    protected $hidden = ['token'];

    protected $casts = [
        'opens' => 'integer',
        'expires_at' => 'datetime',
        'stopped_at' => 'datetime',
        'first_opened_at' => 'datetime',
        'last_opened_at' => 'datetime',
    ];

    /** What the link is worth right now: active, stopped or expired. A demo switched off stops all its links. */
    public function status(): string
    {
        if ($this->stopped_at !== null || ($this->relationLoaded('demo') && $this->demo && ! $this->demo->is_active)) {
            return self::STOPPED;
        }
        if ($this->expires_at === null || $this->expires_at->isPast()) {
            return self::EXPIRED;
        }

        return self::ACTIVE;
    }

    public function demo(): BelongsTo
    {
        return $this->belongsTo(Demo::class, 'demo_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function replacement(): BelongsTo
    {
        return $this->belongsTo(self::class, 'replaced_by');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(DemoVisit::class, 'demo_link_id')->latest('created_at');
    }
}
