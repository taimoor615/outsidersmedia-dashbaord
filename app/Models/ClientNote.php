<?php

namespace App\Models;

use App\Models\Scopes\HideDemoScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientNote extends Model
{
    protected $fillable = ['client_id', 'added_by', 'author_name', 'note'];

    // Demo Mode: statistics screens hide the demo client's notes (inert unless the request asks for it)
    protected static function booted(): void
    {
        static::addGlobalScope(new HideDemoScope);
    }

    // Demo Mode: everything except the demo client's notes
    public function scopeReal($query)
    {
        HideDemoScope::constrain($query, $this);

        return $query;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function addedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'added_by');
    }

    public function isFromClient(): bool
    {
        return is_null($this->added_by);
    }
}
