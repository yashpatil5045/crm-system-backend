<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FacebookPage extends Model
{
    protected $guarded = [];

    protected $hidden = [
        'page_token',
    ];

    protected function casts(): array
    {
        return [
            'page_token' => 'encrypted',
            'is_subscribed' => 'boolean',
            'is_active' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function facebookUser(): BelongsTo
    {
        return $this->belongsTo(FacebookUser::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(LeadSource::class, 'facebook_page_id');
    }
}
