<?php

namespace App\Jobs;

use App\Models\Delivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class DeliverLeadJob implements ShouldQueue
{
    use Queueable;

    public int $tries;

    public function __construct(public int $deliveryId)
    {
        $this->tries = max(1, (int) config('leadhub.delivery.max_tries', 5));
    }

    /**
     * Backoff intervals in seconds: 30s, 2m, 10m, 30m.
     *
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    public function handle(): void
    {
        $delivery = Delivery::with(['lead.source', 'destination'])->find($this->deliveryId);

        if (! $delivery || ! $delivery->lead || ! $delivery->destination || ! $delivery->destination->is_active) {
            return;
        }

        $destination = $delivery->destination;
        $maxTries = max(1, $this->tries);
        $currentAttempt = $delivery->attempts + 1;
        $queueAttempt = $this->job ? $this->attempts() : 1;

        $body = json_encode([
            'event' => 'lead.created',
            'lead' => $delivery->lead->toPayload(),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $signature = 'sha256='.hash_hmac('sha256', (string) $body, (string) $destination->signing_secret);

        $headers = array_merge($destination->authHeaders(), [
            'Content-Type' => 'application/json',
            'X-LeadHub-Signature' => $signature,
        ]);

        try {
            $response = Http::timeout((int) config('leadhub.delivery.timeout_seconds', 15))
                ->withHeaders($headers)
                ->withBody((string) $body, 'application/json')
                ->post($destination->url);

            if ($response->successful()) {
                $delivery->update([
                    'status' => 'success',
                    'attempts' => $currentAttempt,
                    'http_status' => $response->status(),
                    'response_body' => Str::limit($response->body(), 2000),
                    'error' => null,
                    'delivered_at' => now(),
                ]);

                return;
            }

            $status = $queueAttempt >= $maxTries ? 'dead' : 'failed';
            $error = 'HTTP '.$response->status();

            $delivery->update([
                'status' => $status,
                'attempts' => $currentAttempt,
                'http_status' => $response->status(),
                'response_body' => Str::limit($response->body(), 2000),
                'error' => $error,
            ]);

            if ($this->shouldRethrowForRetry()) {
                throw new \RuntimeException($error);
            }
        } catch (\Throwable $e) {
            if ($delivery->fresh()?->status === 'failed' || $delivery->fresh()?->status === 'dead') {
                if ($this->shouldRethrowForRetry()) {
                    throw $e;
                }

                return;
            }

            $status = $queueAttempt >= $maxTries ? 'dead' : 'failed';

            $delivery->update([
                'status' => $status,
                'attempts' => $currentAttempt,
                'error' => Str::limit($e->getMessage(), 1000),
            ]);

            if ($this->shouldRethrowForRetry()) {
                throw $e;
            }
        }
    }

    public function failed(\Throwable $exception): void
    {
        $delivery = Delivery::find($this->deliveryId);
        if ($delivery && $delivery->status !== 'success') {
            $delivery->update([
                'status' => 'dead',
                'error' => Str::limit($exception->getMessage(), 1000),
            ]);
        }
    }

    private function shouldRethrowForRetry(): bool
    {
        return $this->job !== null && $this->job->getConnectionName() !== 'sync';
    }
}
