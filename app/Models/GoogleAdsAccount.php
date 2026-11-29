<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Http;

class GoogleAdsAccount extends Model
{
    protected $guarded = [];

    protected $hidden = [
        'refresh_token',
        'access_token',
    ];

    protected function casts(): array
    {
        return [
            'refresh_token' => 'encrypted',
            'access_token' => 'encrypted',
            'token_expires_at' => 'datetime',
            'is_active' => 'boolean',
            'last_synced_at' => 'datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function sources(): HasMany
    {
        return $this->hasMany(LeadSource::class, 'google_ads_account_id');
    }

    /**
     * Return a valid OAuth access token, refreshing via refresh_token when expired.
     */
    public function ensureAccessToken(): string
    {
        if (
            $this->access_token
            && $this->token_expires_at
            && $this->token_expires_at->isFuture()
            && $this->token_expires_at->gt(now()->addMinutes(2))
        ) {
            return $this->access_token;
        }

        if (! $this->refresh_token) {
            throw new \RuntimeException('Missing Google Ads refresh token. Reconnect Google Ads.');
        }

        $response = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
            'client_id' => config('leadhub.google.client_id'),
            'client_secret' => config('leadhub.google.client_secret'),
            'refresh_token' => $this->refresh_token,
            'grant_type' => 'refresh_token',
        ]);

        if (! $response->successful()) {
            throw new \RuntimeException('Failed to refresh Google Ads access token (HTTP '.$response->status().').');
        }

        $data = $response->json();
        $accessToken = (string) ($data['access_token'] ?? '');
        if ($accessToken === '') {
            throw new \RuntimeException('Google OAuth token refresh returned no access_token.');
        }

        $expiresIn = (int) ($data['expires_in'] ?? 3600);
        $this->update([
            'access_token' => $accessToken,
            'token_expires_at' => now()->addSeconds($expiresIn),
        ]);

        return $accessToken;
    }
}
