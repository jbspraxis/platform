<?php

namespace App\Models\Demos;

use App\Models\Organization;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One clickable concept on demo.jbspraxis.com/{slug} (docs/DEMO_LINKS.md). Its files live on the gate; HQ keeps
 * who may open it.
 */
class Demo extends Model
{
    use HasUuids;

    protected $table = 'demos';

    protected $guarded = ['id'];

    protected $casts = ['is_active' => 'boolean'];

    public function links(): HasMany
    {
        return $this->hasMany(DemoLink::class, 'demo_id')->latest('created_at');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }
}
