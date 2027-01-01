<?php

namespace App\Models;

use App\Models\Scopes\HideDemoScope;
use App\Support\DemoContext;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Client extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'website_url',
        'location',
        'business_description',
        'unique_value',
        'target_audience',
        'social_goals',
        'brand_tone',
        'content_types',
        'content_to_avoid',
        'preferred_cta',
        'share_third_party_content',
        'preferred_sources',
        'keywords',
        'competitors',
        'brand_assets_link',
        'timezone',
        'posting_days',
        'posting_times',
        'needs_approval',
        'approval_emails',
        'additional_notes',
        'plan_type',
        'posts_per_month',
        'networks',
        'network_links',
        'content_mix',
        'status',
        'is_demo',
        'created_by',
        'share_token',
    ];

    protected $casts = [
        'social_goals' => 'array',
        'brand_tone' => 'array',
        'content_types' => 'array',
        'posting_days'  => 'array',
        'posting_times' => 'array',
        'networks' => 'array',
        'network_links' => 'array',
        'share_third_party_content' => 'boolean',
        'needs_approval' => 'boolean',
        'is_demo' => 'boolean',
        'content_mix' => 'array',
    ];

    // Relationships
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    // Boot method to generate share token
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($client) {
            if (empty($client->share_token)) {
                $client->share_token = Str::random(16);
            }
        });
    }

    // Demo Mode: statistics screens hide the demo client (inert unless the request asks for it)
    protected static function booted(): void
    {
        static::addGlobalScope(new HideDemoScope);

        // the request's cached list of demo client ids must follow any change to the clients
        $forgetDemoIds = fn () => app(DemoContext::class)->forgetDemoClientIds();
        static::saved($forgetDemoIds);
        static::deleted($forgetDemoIds);
        static::restored($forgetDemoIds);
        static::forceDeleted($forgetDemoIds);
    }

    // Check if client is active
    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    // Get share URL (the demo client has one permanent public address instead of a token link)
    public function getShareUrlAttribute(): string
    {
        if ($this->is_demo) {
            return route('demo.show');
        }

        return route('client.view', ['token' => $this->share_token]);
    }

    // Scope for active clients
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    // Demo Mode: only the demo client
    public function scopeDemo($query)
    {
        return $query->where($this->qualifyColumn('is_demo'), true);
    }

    // Demo Mode: everything except the demo client (use on statistics and publishing queries)
    public function scopeReal($query)
    {
        HideDemoScope::constrain($query, $this);

        return $query;
    }

    // The client the public /demo page shows, or null when there is none or it was switched off (inactive)
    public static function activeDemo(): ?self
    {
        try {
            return static::query()->demo()->where('status', 'active')->first();
        } catch (QueryException $e) {
            // The new code is live but the migration has not run yet (1054 = unknown column): there is no
            // demo client yet, so /demo shows its "not available" page instead of an error page.
            if (($e->errorInfo[1] ?? null) === 1054) {
                return null;
            }

            throw $e;
        }
    }

    // A client with scheduled or published posts must never be turned into the public demo
    public function hasLivePosts(): bool
    {
        return $this->posts()->whereIn('status', ['scheduled', 'published'])->exists();
    }

    // Get plan details
    public function getPlanDetailsAttribute(): array
    {
        $plans = [
            'starter' => ['posts' => 8, 'networks' => 2, 'price' => 359],
            'business' => ['posts' => 12, 'networks' => 4, 'price' => 539],
            'scale' => ['posts' => 16, 'networks' => 2, 'price' => 659],
        ];

        return $plans[$this->plan_type] ?? $plans['starter'];
    }

    public function posts(): HasMany
    {
        return $this->hasMany(Post::class);
    }

    public function notes(): HasMany
    {
        return $this->hasMany(ClientNote::class);
    }
}
