<?php

namespace App\Http\Controllers;

use App\Models\FacebookPage;
use App\Models\FacebookUser;
use App\Models\InboundEvent;
use App\Models\Lead;
use App\Models\LeadSource;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class FacebookController extends Controller
{
    public function connect(Request $request): JsonResponse
    {
        $version = config('leadhub.meta.graph_version', 'v22.0');
        $state = Crypt::encryptString(json_encode([
            'customer_id' => $request->user()->customer_id,
            'time' => now()->timestamp,
        ]));

        $url = 'https://www.facebook.com/'.$version.'/dialog/oauth?'.http_build_query([
            'client_id' => config('leadhub.meta.app_id'),
            'redirect_uri' => config('leadhub.meta.redirect_uri'),
            'scope' => config('leadhub.meta.scopes'),
            'state' => $state,
            'response_type' => 'code',
        ]);

        return response()->json(['url' => $url]);
    }

    public function callback(Request $request): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('leadhub.frontend_url'), '/');

        if ($request->filled('error')) {
            $reason = (string) ($request->query('error_description') ?? $request->query('error'));

            return redirect()->away($frontendUrl.'/connections?error='.urlencode($reason));
        }

        try {
            $stateJson = Crypt::decryptString((string) $request->query('state', ''));
            $state = json_decode($stateJson, true);

            if (
                ! is_array($state)
                || empty($state['customer_id'])
                || empty($state['time'])
                || (now()->timestamp - (int) $state['time']) > 900
            ) {
                return redirect()->away($frontendUrl.'/connections?error='.urlencode('OAuth state expired or invalid.'));
            }

            $customerId = (int) $state['customer_id'];
            $code = (string) $request->query('code', '');
            if ($code === '') {
                return redirect()->away($frontendUrl.'/connections?error='.urlencode('Missing authorization code.'));
            }

            $version = config('leadhub.meta.graph_version', 'v22.0');
            $graphBase = 'https://graph.facebook.com/'.$version;

            // 1. Exchange code for short-lived token
            $shortResp = Http::timeout(15)->get($graphBase.'/oauth/access_token', [
                'client_id' => config('leadhub.meta.app_id'),
                'client_secret' => config('leadhub.meta.app_secret'),
                'redirect_uri' => config('leadhub.meta.redirect_uri'),
                'code' => $code,
            ]);

            if (! $shortResp->successful() || empty($shortResp->json('access_token'))) {
                return redirect()->away($frontendUrl.'/connections?error='.urlencode('Failed to exchange Facebook authorization code.'));
            }

            $shortToken = (string) $shortResp->json('access_token');

            // 2. Exchange for long-lived user token
            $longResp = Http::timeout(15)->get($graphBase.'/oauth/access_token', [
                'grant_type' => 'fb_exchange_token',
                'client_id' => config('leadhub.meta.app_id'),
                'client_secret' => config('leadhub.meta.app_secret'),
                'fb_exchange_token' => $shortToken,
            ]);

            $longToken = (string) ($longResp->json('access_token') ?: $shortToken);
            $expiresIn = $longResp->json('expires_in');

            // 3. Fetch /me
            $meResp = Http::timeout(15)->get($graphBase.'/me', [
                'fields' => 'id,name,email',
                'access_token' => $longToken,
            ]);

            if (! $meResp->successful() || empty($meResp->json('id'))) {
                return redirect()->away($frontendUrl.'/connections?error='.urlencode('Failed to fetch Facebook user profile.'));
            }

            $me = $meResp->json();

            $fbUser = FacebookUser::updateOrCreate(
                [
                    'customer_id' => $customerId,
                    'fb_user_id' => (string) $me['id'],
                ],
                [
                    'name' => $me['name'] ?? null,
                    'email' => $me['email'] ?? null,
                    'access_token' => $longToken,
                    'token_expires_at' => is_numeric($expiresIn) ? now()->addSeconds((int) $expiresIn) : null,
                ]
            );

            // 4. Fetch /me/accounts (pages)
            $pagesResp = Http::timeout(15)->get($graphBase.'/me/accounts', [
                'fields' => 'id,name,access_token,link',
                'access_token' => $longToken,
            ]);

            if (! $pagesResp->successful()) {
                return redirect()->away($frontendUrl.'/connections?error='.urlencode('Failed to fetch Facebook Pages.'));
            }

            foreach ($pagesResp->json('data', []) as $pageData) {
                if (empty($pageData['id'])) {
                    continue;
                }

                FacebookPage::updateOrCreate(
                    [
                        'customer_id' => $customerId,
                        'page_id' => (string) $pageData['id'],
                    ],
                    [
                        'facebook_user_id' => $fbUser->id,
                        'name' => (string) ($pageData['name'] ?? 'Page '.$pageData['id']),
                        'page_url' => $pageData['link'] ?? null,
                        'page_token' => $pageData['access_token'] ?? null,
                        'is_active' => true,
                        'last_error' => null,
                    ]
                );
            }

            return redirect()->away($frontendUrl.'/connections?connected=facebook');
        } catch (\Throwable $e) {
            Log::warning('Facebook OAuth callback failed', ['error' => $e->getMessage()]);

            return redirect()->away($frontendUrl.'/connections?error='.urlencode('Facebook connection failed.'));
        }
    }

    public function pages(Request $request): JsonResponse
    {
        $pages = FacebookPage::where('customer_id', $request->user()->customer_id)
            ->withCount('sources')
            ->latest('id')
            ->get();

        return response()->json($pages);
    }

    public function connectPage(Request $request, int $id): JsonResponse
    {
        $page = FacebookPage::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        if (! $page->page_token) {
            return response()->json(['message' => 'Missing page access token. Reconnect Facebook.'], 422);
        }

        $version = config('leadhub.meta.graph_version', 'v22.0');
        $response = Http::asForm()->timeout(15)->post(
            "https://graph.facebook.com/{$version}/{$page->page_id}/subscribed_apps",
            [
                'subscribed_fields' => 'leadgen',
                'access_token' => $page->page_token,
            ]
        );

        if (! $response->successful()) {
            $errorMsg = $response->json('error.message') ?? ('HTTP '.$response->status());
            $page->update(['last_error' => $errorMsg]);

            return response()->json(['message' => 'Failed to subscribe page: '.$errorMsg], 422);
        }

        $page->update([
            'is_subscribed' => true,
            'is_active' => true,
            'last_error' => null,
        ]);

        $synced = $this->syncPageForms($page);

        return response()->json([
            'page' => $page->fresh()->loadCount('sources'),
            'forms_synced' => $synced,
        ]);
    }

    public function syncForms(Request $request, int $id): JsonResponse
    {
        $page = FacebookPage::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        if (! $page->page_token) {
            return response()->json(['message' => 'Missing page access token. Reconnect Facebook.'], 422);
        }

        try {
            $synced = $this->syncPageForms($page);
        } catch (\Throwable $e) {
            $page->update(['last_error' => $e->getMessage()]);

            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'page' => $page->fresh()->loadCount('sources'),
            'forms_synced' => $synced,
        ]);
    }

    public function disconnectPage(Request $request, int $id): JsonResponse
    {
        $page = FacebookPage::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        if ($page->page_token) {
            $version = config('leadhub.meta.graph_version', 'v22.0');
            Http::timeout(15)->delete(
                "https://graph.facebook.com/{$version}/{$page->page_id}/subscribed_apps",
                ['access_token' => $page->page_token]
            );
        }

        $page->update([
            'is_subscribed' => false,
            'is_active' => false,
        ]);

        LeadSource::where('customer_id', $page->customer_id)
            ->where('facebook_page_id', $page->id)
            ->update(['is_active' => false]);

        return response()->json(['message' => 'Page disconnected.']);
    }

    public function webhook(Request $request): Response|JsonResponse
    {
        if ($request->isMethod('get')) {
            $mode = (string) $request->query('hub_mode', '');
            $token = (string) $request->query('hub_verify_token', '');
            $expectedToken = (string) config('leadhub.meta.webhook_verify_token', '');

            if ($mode === 'subscribe' && $expectedToken !== '' && hash_equals($expectedToken, $token)) {
                return response((string) $request->query('hub_challenge', ''), 200)
                    ->header('Content-Type', 'text/plain');
            }

            return response()->json(['message' => 'Verification failed.'], 403);
        }

        $rawBody = $request->getContent();
        $appSecret = (string) config('leadhub.meta.app_secret', '');
        $expectedSig = 'sha256='.hash_hmac('sha256', $rawBody, $appSecret);
        $receivedSig = (string) $request->header('X-Hub-Signature-256', '');

        if ($appSecret === '' || $receivedSig === '' || ! hash_equals($expectedSig, $receivedSig)) {
            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            $payload = $request->all();
        }

        $headers = array_filter([
            'x-hub-signature-256' => $receivedSig,
            'content-type' => $request->header('Content-Type'),
            'user-agent' => $request->header('User-Agent'),
        ]);

        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change) || ($change['field'] ?? null) !== 'leadgen') {
                    continue;
                }

                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $pageId = (string) ($value['page_id'] ?? $entry['id'] ?? '');
                $formId = (string) ($value['form_id'] ?? '');
                $leadgenId = (string) ($value['leadgen_id'] ?? '');

                $page = $pageId !== ''
                    ? FacebookPage::where('page_id', $pageId)->where('is_active', true)->first()
                    : null;

                $source = ($page && $formId !== '')
                    ? LeadSource::where('customer_id', $page->customer_id)
                        ->where('source_type', 'facebook')
                        ->where('external_id', $formId)
                        ->first()
                    : null;

                $event = InboundEvent::create([
                    'customer_id' => $page?->customer_id,
                    'lead_source_id' => $source?->id,
                    'source_type' => 'facebook',
                    'external_lead_id' => $leadgenId !== '' ? $leadgenId : null,
                    'payload' => InboundEvent::trimPayload($value),
                    'headers' => $headers,
                    'signature_valid' => true,
                    'processing_status' => 'received',
                ]);

                dispatch(fn () => self::processLeadgen($event->id))->afterResponse();
            }
        }

        return response()->json(['status' => 'ok'], 200);
    }

    public static function processLeadgen(int $eventId): void
    {
        $event = InboundEvent::find($eventId);
        if (! $event) {
            return;
        }

        $value = $event->payload ?? [];
        $leadgenId = (string) ($value['leadgen_id'] ?? $event->external_lead_id ?? '');
        $pageId = (string) ($value['page_id'] ?? '');
        $formId = (string) ($value['form_id'] ?? '');

        if ($leadgenId === '' || $pageId === '') {
            $event->update([
                'processing_status' => 'failed',
                'processing_error' => 'Missing leadgen_id or page_id.',
                'processed_at' => now(),
            ]);

            return;
        }

        $pageQuery = FacebookPage::where('page_id', $pageId);
        if ($event->customer_id) {
            $pageQuery->where('customer_id', $event->customer_id);
        }
        $page = $pageQuery->where('is_active', true)->first();

        if (! $page || ! $page->page_token) {
            $event->update([
                'processing_status' => 'failed',
                'processing_error' => 'Active Facebook page or page token not found.',
                'processed_at' => now(),
            ]);

            return;
        }

        $version = config('leadhub.meta.graph_version', 'v22.0');
        $response = Http::timeout(15)->get("https://graph.facebook.com/{$version}/{$leadgenId}", [
            'access_token' => $page->page_token,
        ]);

        if (! $response->successful()) {
            $errorMsg = $response->json('error.message') ?? ('Graph API HTTP '.$response->status());
            $page->update(['last_error' => $errorMsg]);
            $event->update([
                'processing_status' => 'failed',
                'processing_error' => $errorMsg,
                'processed_at' => now(),
            ]);

            return;
        }

        $leadData = $response->json();
        $flat = [];
        foreach ($leadData['field_data'] ?? [] as $field) {
            $name = $field['name'] ?? null;
            if (! is_string($name) || $name === '') {
                continue;
            }
            $values = $field['values'] ?? [];
            $flat[$name] = count($values) === 1 ? $values[0] : implode(', ', array_map('strval', $values));
        }

        $resolvedFormId = (string) ($leadData['form_id'] ?? $formId);
        $source = $event->leadSource;
        if (! $source) {
            $source = LeadSource::firstOrCreate(
                [
                    'customer_id' => $page->customer_id,
                    'source_type' => 'facebook',
                    'external_id' => $resolvedFormId !== '' ? $resolvedFormId : $page->page_id,
                ],
                [
                    'integration_mode' => 'connector',
                    'facebook_page_id' => $page->id,
                    'name' => $page->name.' - Instant Form',
                    'is_active' => true,
                ]
            );
        }

        if (! $source->is_active) {
            $event->update([
                'customer_id' => $page->customer_id,
                'lead_source_id' => $source->id,
                'processing_status' => 'ignored',
                'processing_error' => 'Facebook form source is inactive.',
                'processed_at' => now(),
            ]);

            return;
        }

        $shaped = Lead::shape($flat, $source->field_mapping);
        $meta = array_filter([
            'page_id' => $page->page_id,
            'page_name' => $page->name,
            'form_id' => $resolvedFormId ?: null,
            'form_name' => $source->name,
            'ad_id' => $value['ad_id'] ?? ($leadData['ad_id'] ?? null),
            'ad_name' => $leadData['ad_name'] ?? null,
            'campaign_name' => $leadData['campaign_name'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        $createdTime = null;
        if (! empty($value['created_time']) && is_numeric($value['created_time'])) {
            $createdTime = Carbon::createFromTimestamp((int) $value['created_time']);
        } elseif (! empty($leadData['created_time'])) {
            $createdTime = Carbon::parse((string) $leadData['created_time']);
        }

        Lead::ingest($source, $leadgenId, $shaped, $meta, $event->id, $createdTime);

        $event->update([
            'customer_id' => $page->customer_id,
            'lead_source_id' => $source->id,
            'external_lead_id' => $leadgenId,
            'processing_status' => 'processed',
            'processing_error' => null,
            'processed_at' => now(),
        ]);
    }

    private function syncPageForms(FacebookPage $page): int
    {
        $version = config('leadhub.meta.graph_version', 'v22.0');
        $response = Http::timeout(15)->get("https://graph.facebook.com/{$version}/{$page->page_id}/leadgen_forms", [
            'fields' => 'id,name,status',
            'access_token' => $page->page_token,
        ]);

        if (! $response->successful()) {
            $errorMsg = $response->json('error.message') ?? ('HTTP '.$response->status());
            throw new \RuntimeException('Failed to sync Facebook forms: '.$errorMsg);
        }

        $forms = $response->json('data', []);
        foreach ($forms as $form) {
            if (empty($form['id'])) {
                continue;
            }

            LeadSource::updateOrCreate(
                [
                    'customer_id' => $page->customer_id,
                    'source_type' => 'facebook',
                    'external_id' => (string) $form['id'],
                ],
                [
                    'integration_mode' => 'connector',
                    'facebook_page_id' => $page->id,
                    'name' => (string) ($form['name'] ?? 'Form '.$form['id']),
                    'is_active' => strtoupper((string) ($form['status'] ?? 'ACTIVE')) === 'ACTIVE',
                ]
            );
        }

        $page->update([
            'last_synced_at' => now(),
            'last_error' => null,
        ]);

        return count($forms);
    }
}
