<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class InboundEvent extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'headers' => 'array',
            'signature_valid' => 'boolean',
            'processed_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function leadSource(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class);
    }

    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /**
     * Recursively trim oversized string fields before storing raw inbound payloads.
     */
    public static function trimPayload(array $payload, int $maxLength = 10000): array
    {
        $trimmed = [];

        foreach ($payload as $key => $value) {
            if (is_string($value)) {
                $trimmed[$key] = Str::limit($value, $maxLength);
            } elseif (is_array($value)) {
                $trimmed[$key] = self::trimPayload($value, $maxLength);
            } else {
                $trimmed[$key] = $value;
            }
        }

        return $trimmed;
    }
}
