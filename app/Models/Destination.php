<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Destination extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'auth' => 'encrypted:array',
            'signing_secret' => 'encrypted',
            'filters' => 'array',
            'is_active' => 'boolean',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /**
     * Resolve custom auth headers into a flat header => value array.
     */
    public function authHeaders(): array
    {
        $auth = $this->auth;
        if (! is_array($auth) || $auth === []) {
            return [];
        }

        if (isset($auth['name'], $auth['value']) && is_string($auth['name']) && $auth['name'] !== '') {
            return [$auth['name'] => (string) $auth['value']];
        }

        $headers = [];
        foreach ($auth as $key => $value) {
            if (is_string($key) && $key !== '' && is_scalar($value)) {
                $headers[$key] = (string) $value;
            }
        }

        return $headers;
    }
}
