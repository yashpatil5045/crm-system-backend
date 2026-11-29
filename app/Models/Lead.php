<?php

namespace App\Models;

use App\Jobs\DeliverLeadJob;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Lead extends Model
{
    protected $guarded = [];

    protected $attributes = [
        'stage' => 'New',
    ];

    protected $appends = ['phone'];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'source_meta' => 'array',
            'received_at' => 'datetime',
        ];
    }

    public function getPhoneAttribute(): ?string
    {
        return $this->phone_e164;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'lead_source_id');
    }

    public function inboundEvent(): BelongsTo
    {
        return $this->belongsTo(InboundEvent::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(Delivery::class);
    }

    /**
     * Normalize a phone string to E.164.
     * 10 digits -> +91..., 12 digits starting with 91 -> +91..., otherwise +digits.
     */
    public static function phone(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $value);
        if (! is_string($digits) || $digits === '') {
            return null;
        }

        if (strlen($digits) === 10) {
            return '+91'.$digits;
        }

        if (strlen($digits) === 12 && str_starts_with($digits, '91')) {
            return '+'.$digits;
        }

        return '+'.$digits;
    }

    /**
     * Apply source field_mapping and resolve canonical name, email, and phone fields
     * while preserving all original and mapped fields inside `data`.
     */
    public static function shape(array $flat, ?array $map = null): array
    {
        $working = $flat;

        if (! empty($map)) {
            $lowerIndex = self::lowercaseKeyIndex($flat);

            foreach ($map as $sourceKey => $targetKey) {
                if (! is_string($targetKey) || trim($targetKey) === '') {
                    continue;
                }

                $sourceKeyStr = (string) $sourceKey;
                if (array_key_exists($sourceKeyStr, $flat)) {
                    $working[$targetKey] = $flat[$sourceKeyStr];
                } else {
                    $lowerSource = strtolower(trim($sourceKeyStr));
                    if (array_key_exists($lowerSource, $lowerIndex)) {
                        $working[$targetKey] = $flat[$lowerIndex[$lowerSource]];
                    }
                }
            }
        }

        $lowerValues = [];
        foreach ($working as $key => $val) {
            $lowerValues[strtolower(trim((string) $key))] = $val;
        }

        $name = self::firstNonEmpty($lowerValues, ['name', 'full_name', 'fullname', 'sender_name']);
        if ($name === null) {
            $first = self::firstNonEmpty($lowerValues, ['first_name', 'firstname']);
            $last = self::firstNonEmpty($lowerValues, ['last_name', 'lastname']);
            $combined = trim(($first ?? '').' '.($last ?? ''));
            $name = $combined !== '' ? $combined : null;
        }

        $email = self::firstNonEmpty($lowerValues, ['email', 'email_address', 'sender_email', 'work_email']);
        if ($email !== null) {
            $email = strtolower(trim($email));
        }

        $rawPhone = self::firstNonEmpty($lowerValues, [
            'phone',
            'phone_number',
            'mobile',
            'sender_mobile',
            'contact_number',
            'whatsapp_number',
        ]);

        return [
            'name' => $name,
            'email' => $email,
            'phone_e164' => self::phone($rawPhone),
            'data' => $working,
        ];
    }

    /**
     * Idempotently create or update a lead on (customer_id, source_type, external_lead_id).
     * New leads increment the source counter and trigger outbound delivery.
     */
    public static function ingest(
        LeadSource $source,
        string $externalId,
        array $shaped,
        array $meta = [],
        ?int $eventId = null,
        ?CarbonInterface $time = null
    ): self {
        $receivedAt = $time ?? now();

        $lead = self::updateOrCreate(
            [
                'customer_id' => $source->customer_id,
                'source_type' => $source->source_type,
                'external_lead_id' => $externalId,
            ],
            [
                'lead_source_id' => $source->id,
                'inbound_event_id' => $eventId,
                'name' => $shaped['name'] ?? null,
                'email' => $shaped['email'] ?? null,
                'phone_e164' => $shaped['phone_e164'] ?? null,
                'data' => $shaped['data'] ?? [],
                'source_meta' => $meta,
                'received_at' => $receivedAt,
            ]
        );

        if ($lead->wasRecentlyCreated) {
            $source->increment('leads_count');
            $source->update(['last_lead_at' => $receivedAt]);
            $lead->deliver();
        }

        return $lead;
    }

    /**
     * Queue outbound webhook deliveries for all active matching customer destinations.
     */
    public function deliver(): void
    {
        $destinations = Destination::where('customer_id', $this->customer_id)
            ->where('is_active', true)
            ->get();

        foreach ($destinations as $destination) {
            $filters = $destination->filters ?? [];
            $allowedSources = $filters['source_type'] ?? null;

            if (is_array($allowedSources) && count($allowedSources) > 0) {
                if (! in_array($this->source_type, $allowedSources, true)) {
                    continue;
                }
            }

            $delivery = Delivery::create([
                'customer_id' => $this->customer_id,
                'lead_id' => $this->id,
                'destination_id' => $destination->id,
                'status' => 'pending',
                'attempts' => 0,
            ]);

            DeliverLeadJob::dispatch($delivery->id);
        }
    }

    public function toPayload(): array
    {
        $this->loadMissing('source');

        return [
            'id' => $this->id,
            'source_type' => $this->source_type,
            'source' => $this->source?->name,
            'external_lead_id' => $this->external_lead_id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone_e164,
            'stage' => $this->stage ?? 'New',
            'data' => $this->data ?? [],
            'source_meta' => $this->source_meta ?? [],
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    private static function lowercaseKeyIndex(array $array): array
    {
        $index = [];
        foreach (array_keys($array) as $key) {
            $index[strtolower(trim((string) $key))] = $key;
        }

        return $index;
    }

    private static function firstNonEmpty(array $lowerValues, array $aliases): ?string
    {
        foreach ($aliases as $alias) {
            if (! array_key_exists($alias, $lowerValues)) {
                continue;
            }

            $value = $lowerValues[$alias];
            if (is_scalar($value)) {
                $str = trim((string) $value);
                if ($str !== '') {
                    return $str;
                }
            }
        }

        return null;
    }
}
