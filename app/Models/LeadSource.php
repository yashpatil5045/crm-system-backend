<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LeadSource extends Model
{
    protected $guarded = [];

    protected $appends = ['webhook_url'];

    protected function casts(): array
    {
        return [
            'inbound_secret' => 'encrypted',
            'field_mapping' => 'array',
            'config' => 'array',
            'is_active' => 'boolean',
            'leads_count' => 'integer',
            'last_lead_at' => 'datetime',
        ];
    }

    public function getWebhookUrlAttribute(): ?string
    {
        if (! $this->inbound_token) {
            return null;
        }

        return config('leadhub.public_webhook_base_url').'/api/hook/'.$this->inbound_token;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function facebookPage(): BelongsTo
    {
        return $this->belongsTo(FacebookPage::class);
    }

    public function googleAdsAccount(): BelongsTo
    {
        return $this->belongsTo(GoogleAdsAccount::class);
    }

    public function inboundEvents(): HasMany
    {
        return $this->hasMany(InboundEvent::class);
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }
}
