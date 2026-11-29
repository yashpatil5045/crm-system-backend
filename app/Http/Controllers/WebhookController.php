<?php

namespace App\Http\Controllers;

use App\Models\InboundEvent;
use App\Models\Lead;
use App\Models\LeadSource;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WebhookController extends Controller
{
    public function receive(Request $request, string $token): JsonResponse
    {
        $source = LeadSource::where('inbound_token', $token)
            ->where('is_active', true)
            ->first();

        if (! $source) {
            return response()->json(['message' => 'Webhook source not found or inactive.'], 404);
        }

        $allowedOrigins = $source->config['allowed_origins'] ?? null;
        if (is_array($allowedOrigins) && count($allowedOrigins) > 0) {
            $origin = (string) $request->header('Origin', '');
            if ($origin !== '' && ! in_array($origin, $allowedOrigins, true)) {
                return response()->json(['message' => 'Origin not allowed.'], 403);
            }
        }

        $payload = $request->all();
        if ($payload === [] && $request->getContent() !== '') {
            $decoded = json_decode($request->getContent(), true);
            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        $headers = array_filter([
            'content-type' => $request->header('Content-Type'),
            'user-agent' => $request->header('User-Agent'),
            'origin' => $request->header('Origin'),
            'referer' => $request->header('Referer'),
        ]);

        $signatureValid = null;
        if ($source->source_type === 'google_ads') {
            $expectedKey = (string) ($source->inbound_secret ?? '');
            $receivedKey = (string) ($payload['google_key'] ?? '');
            $signatureValid = $expectedKey !== '' && $receivedKey !== '' && hash_equals($expectedKey, $receivedKey);

            if (! $signatureValid) {
                InboundEvent::create([
                    'customer_id' => $source->customer_id,
                    'lead_source_id' => $source->id,
                    'source_type' => $source->source_type,
                    'external_lead_id' => isset($payload['lead_id']) ? (string) $payload['lead_id'] : null,
                    'payload' => InboundEvent::trimPayload($payload),
                    'headers' => $headers,
                    'signature_valid' => false,
                    'processing_status' => 'failed',
                    'processing_error' => 'Invalid google_key.',
                    'processed_at' => now(),
                ]);

                return response()->json(['message' => 'Invalid google_key.'], 401);
            }
        }

        $event = InboundEvent::create([
            'customer_id' => $source->customer_id,
            'lead_source_id' => $source->id,
            'source_type' => $source->source_type,
            'payload' => InboundEvent::trimPayload($payload),
            'headers' => $headers,
            'signature_valid' => $signatureValid,
            'processing_status' => 'received',
        ]);

        [$statusCode, $body] = self::process($event);

        return response()->json($body, $statusCode);
    }

    /**
     * Parse an InboundEvent according to its source_type and ingest leads.
     * Reused by event replay.
     *
     * @return array{0: int, 1: array<string, mixed>}
     */
    public static function process(InboundEvent $event): array
    {
        $source = $event->leadSource;
        if (! $source) {
            $event->update([
                'processing_status' => 'failed',
                'processing_error' => 'Lead source not found.',
                'processed_at' => now(),
            ]);

            return [422, ['message' => 'Lead source not found.']];
        }

        $payload = is_array($event->payload) ? $event->payload : [];

        try {
            return match ($event->source_type) {
                'webform' => self::processWebform($event, $source, $payload),
                'indiamart' => self::processIndiaMart($event, $source, $payload),
                'interakt' => self::processInterakt($event, $source, $payload),
                'google_ads' => self::processGoogleAdsWebhook($event, $source, $payload),
                default => self::markFailed($event, 'Unsupported source_type: '.$event->source_type, 422),
            };
        } catch (\Throwable $e) {
            return self::markFailed($event, $e->getMessage(), 422);
        }
    }

    private static function processWebform(InboundEvent $event, LeadSource $source, array $payload): array
    {
        if (! empty($payload['_hp'])) {
            $event->update([
                'processing_status' => 'ignored',
                'processing_error' => 'Honeypot field filled.',
                'processed_at' => now(),
            ]);

            return [200, ['status' => 'ignored']];
        }

        $meta = [];
        $flat = [];

        foreach ($payload as $key => $value) {
            $keyStr = (string) $key;

            if ($keyStr === '_url') {
                $meta['page_url'] = $value;

                continue;
            }
            if ($keyStr === '_ref') {
                $meta['referrer'] = $value;

                continue;
            }
            if (str_starts_with($keyStr, '_')) {
                continue;
            }
            if (str_starts_with(strtolower($keyStr), 'utm_')) {
                $meta[strtolower($keyStr)] = $value;
            }

            $flat[$keyStr] = $value;
        }

        $shaped = Lead::shape($flat, $source->field_mapping);

        if (empty($shaped['email']) && empty($shaped['phone_e164'])) {
            return self::markFailed($event, 'Email or phone is required.', 422);
        }

        $externalId = ! empty($payload['_id'])
            ? (string) $payload['_id']
            : hash('sha256', ($shaped['email'] ?? '').'|'.($shaped['phone_e164'] ?? '').'|'.$event->id);

        Lead::ingest($source, $externalId, $shaped, $meta, $event->id, $event->created_at);

        $event->update([
            'external_lead_id' => $externalId,
            'processing_status' => 'processed',
            'processing_error' => null,
            'processed_at' => now(),
        ]);

        return [200, ['status' => 'processed', 'external_lead_id' => $externalId]];
    }

    private static function processIndiaMart(InboundEvent $event, LeadSource $source, array $payload): array
    {
        $root = (isset($payload['body']) && is_array($payload['body'])) ? $payload['body'] : $payload;

        $items = [];
        if (isset($root['RESPONSE']) && is_array($root['RESPONSE'])) {
            $items = array_is_list($root['RESPONSE']) ? $root['RESPONSE'] : [$root['RESPONSE']];
        } elseif (isset($root['UNIQUE_QUERY_ID'])) {
            $items = [$root];
        } elseif ($root !== [] && array_is_list($root)) {
            $items = $root;
        } else {
            return self::markFailed($event, 'Invalid IndiaMART payload: missing RESPONSE.', 422);
        }

        if ($items === []) {
            $event->update([
                'processing_status' => 'ignored',
                'processing_error' => 'Empty IndiaMART RESPONSE list.',
                'processed_at' => now(),
            ]);

            return [200, ['status' => 'ignored']];
        }

        $lastExternalId = null;
        foreach ($items as $item) {
            if (! is_array($item) || empty($item['UNIQUE_QUERY_ID'])) {
                return self::markFailed($event, 'Missing UNIQUE_QUERY_ID in IndiaMART lead.', 422);
            }

            $externalId = (string) $item['UNIQUE_QUERY_ID'];
            $lastExternalId = $externalId;

            $flat = $item;
            if (empty($flat['SENDER_MOBILE']) && ! empty($flat['SENDER_MOBILE_ALT'])) {
                $flat['SENDER_MOBILE'] = $flat['SENDER_MOBILE_ALT'];
            }

            $meta = array_filter([
                'query_type' => $item['QUERY_TYPE'] ?? null,
                'subject' => $item['SUBJECT'] ?? null,
                'product' => $item['QUERY_PRODUCT_NAME'] ?? null,
                'category' => $item['QUERY_MCAT_NAME'] ?? null,
                'company' => $item['SENDER_COMPANY'] ?? null,
                'city' => $item['SENDER_CITY'] ?? null,
                'state' => $item['SENDER_STATE'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');

            $time = $event->created_at;
            if (! empty($item['QUERY_TIME'])) {
                try {
                    $time = Carbon::parse((string) $item['QUERY_TIME']);
                } catch (\Throwable) {
                    $time = $event->created_at;
                }
            }

            $shaped = Lead::shape($flat, $source->field_mapping);
            Lead::ingest($source, $externalId, $shaped, $meta, $event->id, $time);
        }

        $event->update([
            'external_lead_id' => $lastExternalId,
            'processing_status' => 'processed',
            'processing_error' => null,
            'processed_at' => now(),
        ]);

        return [200, ['status' => 'processed']];
    }

    private static function processInterakt(InboundEvent $event, LeadSource $source, array $payload): array
    {
        $type = (string) ($payload['type'] ?? '');
        if ($type !== 'message_received') {
            $event->update([
                'processing_status' => 'ignored',
                'processing_error' => 'Ignored Interakt event type: '.($type !== '' ? $type : 'unknown'),
                'processed_at' => now(),
            ]);

            return [200, ['status' => 'ignored']];
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $message = is_array($data['message'] ?? null) ? $data['message'] : [];
        $traits = is_array($customer['traits'] ?? null) ? $customer['traits'] : [];

        $rawPhone = (string) ($customer['country_code'] ?? '').(string) ($customer['phone_number'] ?? '');
        $digits = preg_replace('/\D+/', '', $rawPhone);

        if (! is_string($digits) || $digits === '') {
            $event->update([
                'processing_status' => 'failed',
                'processing_error' => 'Missing customer phone number in Interakt payload.',
                'processed_at' => now(),
            ]);

            return [200, ['status' => 'failed', 'message' => 'Missing phone number.']];
        }

        $lastMessage = $message['message'] ?? $message['text'] ?? $message['caption'] ?? null;

        $flat = array_merge($traits, [
            'phone' => $digits,
            'last_message' => $lastMessage,
            'message_type' => $message['message_content_type'] ?? ($message['type'] ?? null),
            'channel' => 'whatsapp',
        ]);

        $meta = array_filter([
            'event_type' => $type,
            'message_id' => $message['id'] ?? null,
            'message_type' => $flat['message_type'] ?? null,
            'last_message' => $lastMessage,
        ], fn ($v) => $v !== null && $v !== '');

        $shaped = Lead::shape($flat, $source->field_mapping);
        Lead::ingest($source, $digits, $shaped, $meta, $event->id, $event->created_at);

        $event->update([
            'external_lead_id' => $digits,
            'processing_status' => 'processed',
            'processing_error' => null,
            'processed_at' => now(),
        ]);

        return [200, ['status' => 'processed', 'external_lead_id' => $digits]];
    }

    private static function processGoogleAdsWebhook(InboundEvent $event, LeadSource $source, array $payload): array
    {
        $expectedKey = (string) ($source->inbound_secret ?? '');
        $receivedKey = (string) ($payload['google_key'] ?? '');
        if ($expectedKey === '' || $receivedKey === '' || ! hash_equals($expectedKey, $receivedKey)) {
            $event->update([
                'signature_valid' => false,
                'processing_status' => 'failed',
                'processing_error' => 'Invalid google_key.',
                'processed_at' => now(),
            ]);

            return [401, ['message' => 'Invalid google_key.']];
        }

        $externalId = (string) ($payload['lead_id'] ?? '');
        if ($externalId === '') {
            return self::markFailed($event, 'Missing lead_id in Google Ads webhook payload.', 422);
        }

        $flat = [];
        foreach ($payload['user_column_data'] ?? [] as $column) {
            if (! is_array($column)) {
                continue;
            }
            $key = strtolower((string) ($column['column_id'] ?? $column['column_name'] ?? ''));
            if ($key !== '' && array_key_exists('string_value', $column)) {
                $flat[$key] = $column['string_value'];
            }
        }

        $meta = array_filter([
            'form_id' => $payload['form_id'] ?? null,
            'campaign_id' => $payload['campaign_id'] ?? null,
            'adgroup_id' => $payload['adgroup_id'] ?? null,
            'creative_id' => $payload['creative_id'] ?? null,
            'gcl_id' => $payload['gcl_id'] ?? null,
            'is_test' => $payload['is_test'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $time = $event->created_at;
        if (! empty($payload['lead_submit_time'])) {
            try {
                $time = Carbon::parse((string) $payload['lead_submit_time']);
            } catch (\Throwable) {
                $time = $event->created_at;
            }
        }

        $shaped = Lead::shape($flat, $source->field_mapping);
        Lead::ingest($source, $externalId, $shaped, $meta, $event->id, $time);

        $event->update([
            'external_lead_id' => $externalId,
            'signature_valid' => true,
            'processing_status' => 'processed',
            'processing_error' => null,
            'processed_at' => now(),
        ]);

        return [200, ['status' => 'processed', 'external_lead_id' => $externalId]];
    }

    private static function markFailed(InboundEvent $event, string $error, int $statusCode): array
    {
        $event->update([
            'processing_status' => 'failed',
            'processing_error' => $error,
            'processed_at' => now(),
        ]);

        return [$statusCode, ['message' => $error]];
    }
}
