<?php

namespace App\Http\Controllers;

use App\Models\GoogleAdsAccount;
use App\Models\InboundEvent;
use App\Models\Lead;
use App\Models\LeadSource;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class GoogleAdsController extends Controller
{
    public function connect(Request $request): JsonResponse
    {
        $state = Crypt::encryptString(json_encode([
            'customer_id' => $request->user()->customer_id,
            'time' => now()->timestamp,
        ]));

        $url = 'https://accounts.google.com/o/oauth2/v2/auth?'.http_build_query([
            'client_id' => config('leadhub.google.client_id'),
            'redirect_uri' => config('leadhub.google.redirect_uri'),
            'response_type' => 'code',
            'scope' => 'https://www.googleapis.com/auth/adwords',
            'access_type' => 'offline',
            'prompt' => 'consent',
            'state' => $state,
        ]);

        return response()->json(['url' => $url]);
    }

    public function callback(Request $request): RedirectResponse
    {
        $frontendUrl = rtrim((string) config('leadhub.frontend_url'), '/');

        if ($request->filled('error')) {
            return redirect()->away($frontendUrl.'/connections?error='.urlencode((string) $request->query('error')));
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

            $tokenResp = Http::asForm()->timeout(15)->post('https://oauth2.googleapis.com/token', [
                'code' => $code,
                'client_id' => config('leadhub.google.client_id'),
                'client_secret' => config('leadhub.google.client_secret'),
                'redirect_uri' => config('leadhub.google.redirect_uri'),
                'grant_type' => 'authorization_code',
            ]);

            if (! $tokenResp->successful() || empty($tokenResp->json('access_token'))) {
                return redirect()->away($frontendUrl.'/connections?error='.urlencode('Failed to exchange Google OAuth code.'));
            }

            $accessToken = (string) $tokenResp->json('access_token');
            $refreshToken = $tokenResp->json('refresh_token');
            $expiresIn = (int) ($tokenResp->json('expires_in') ?? 3600);

            $version = config('leadhub.google.api_version', 'v21');
            $headers = [
                'Authorization' => 'Bearer '.$accessToken,
                'developer-token' => (string) config('leadhub.google.developer_token'),
            ];

            $accessibleResp = Http::withHeaders($headers)
                ->timeout(15)
                ->get("https://googleads.googleapis.com/{$version}/customers:listAccessibleCustomers");

            if (! $accessibleResp->successful()) {
                return redirect()->away($frontendUrl.'/connections?error='.urlencode('Failed to list Google Ads accounts.'));
            }

            foreach ($accessibleResp->json('resourceNames', []) as $resourceName) {
                $adsCustomerId = Str::after((string) $resourceName, 'customers/');
                if ($adsCustomerId === '') {
                    continue;
                }

                $account = GoogleAdsAccount::firstOrNew([
                    'customer_id' => $customerId,
                    'ads_customer_id' => $adsCustomerId,
                ]);

                if (! $account->exists) {
                    $account->is_active = false;
                    $account->name = 'Google Ads '.$adsCustomerId;
                }

                $account->access_token = $accessToken;
                $account->token_expires_at = now()->addSeconds($expiresIn);
                if (is_string($refreshToken) && $refreshToken !== '') {
                    $account->refresh_token = $refreshToken;
                }
                if (config('leadhub.google.login_customer_id')) {
                    $account->login_customer_id = config('leadhub.google.login_customer_id');
                }
                $account->last_error = null;
                $account->save();
            }

            return redirect()->away($frontendUrl.'/connections?connected=google_ads');
        } catch (\Throwable $e) {
            Log::warning('Google Ads OAuth callback failed', ['error' => $e->getMessage()]);

            return redirect()->away($frontendUrl.'/connections?error='.urlencode('Google Ads connection failed.'));
        }
    }

    public function accounts(Request $request): JsonResponse
    {
        $accounts = GoogleAdsAccount::where('customer_id', $request->user()->customer_id)
            ->latest('id')
            ->get();

        return response()->json($accounts);
    }

    public function toggle(Request $request, int $id): JsonResponse
    {
        $account = GoogleAdsAccount::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        $isActive = $request->has('is_active')
            ? $request->boolean('is_active')
            : ! $account->is_active;

        $account->update(['is_active' => $isActive]);

        return response()->json($account->fresh());
    }

    public function sync(Request $request, int $id): JsonResponse
    {
        $account = GoogleAdsAccount::where('customer_id', $request->user()->customer_id)
            ->findOrFail($id);

        try {
            $count = self::syncAccount($account);

            return response()->json([
                'account' => $account->fresh(),
                'leads_synced' => $count,
            ]);
        } catch (\Throwable $e) {
            $account->update(['last_error' => $e->getMessage()]);

            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public static function syncAllActive(): void
    {
        GoogleAdsAccount::where('is_active', true)->each(function (GoogleAdsAccount $account) {
            try {
                self::syncAccount($account);
            } catch (\Throwable $e) {
                $account->update(['last_error' => Str::limit($e->getMessage(), 1000)]);
                Log::warning('Google Ads scheduled sync failed', [
                    'account_id' => $account->id,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    public static function syncAccount(GoogleAdsAccount $account): int
    {
        $accessToken = $account->ensureAccessToken();
        $version = config('leadhub.google.api_version', 'v21');

        $gaql = 'SELECT lead_form_submission_data.id, '
            .'lead_form_submission_data.campaign, '
            .'lead_form_submission_data.ad_group, '
            .'lead_form_submission_data.lead_form, '
            .'lead_form_submission_data.gclid, '
            .'lead_form_submission_data.submission_date_time, '
            .'lead_form_submission_data.lead_form_submission_fields, '
            .'lead_form_submission_data.custom_lead_form_submission_fields '
            .'FROM lead_form_submission_data';

        if ($account->last_synced_at) {
            $since = $account->last_synced_at->copy()->subMinutes(5)->format('Y-m-d H:i:s');
            $gaql .= " WHERE lead_form_submission_data.submission_date_time >= '{$since}'";
        }

        $headers = array_filter([
            'Authorization' => 'Bearer '.$accessToken,
            'developer-token' => config('leadhub.google.developer_token'),
            'login-customer-id' => $account->login_customer_id ?: config('leadhub.google.login_customer_id'),
        ]);

        $response = Http::withHeaders($headers)
            ->timeout(20)
            ->post("https://googleads.googleapis.com/{$version}/customers/{$account->ads_customer_id}/googleAds:search", [
                'query' => $gaql,
            ]);

        if (! $response->successful()) {
            $error = $response->json('error.message') ?? ('Google Ads API HTTP '.$response->status());
            throw new \RuntimeException($error);
        }

        $results = $response->json('results', []);
        $synced = 0;

        foreach ($results as $row) {
            $submission = $row['leadFormSubmissionData'] ?? $row['lead_form_submission_data'] ?? null;
            if (! is_array($submission)) {
                continue;
            }

            $externalId = (string) ($submission['id'] ?? '');
            if ($externalId === '') {
                continue;
            }

            $leadFormResource = (string) ($submission['leadForm'] ?? $submission['lead_form'] ?? $account->ads_customer_id);
            $source = LeadSource::firstOrCreate(
                [
                    'customer_id' => $account->customer_id,
                    'source_type' => 'google_ads',
                    'external_id' => $leadFormResource,
                ],
                [
                    'integration_mode' => 'connector',
                    'google_ads_account_id' => $account->id,
                    'name' => ($account->name ?: 'Google Ads '.$account->ads_customer_id).' - Lead Form',
                    'is_active' => true,
                ]
            );

            $flat = [];
            $fields = $submission['leadFormSubmissionFields'] ?? $submission['lead_form_submission_fields'] ?? [];
            foreach ($fields as $field) {
                $type = strtolower((string) ($field['fieldType'] ?? $field['field_type'] ?? ''));
                $val = $field['fieldValue'] ?? $field['field_value'] ?? null;
                if ($type !== '' && $val !== null) {
                    $flat[$type] = $val;
                }
            }

            $customFields = $submission['customLeadFormSubmissionFields'] ?? $submission['custom_lead_form_submission_fields'] ?? [];
            foreach ($customFields as $custom) {
                $question = trim((string) ($custom['questionText'] ?? $custom['question_text'] ?? ''));
                $val = $custom['fieldValue'] ?? $custom['field_value'] ?? null;
                if ($question !== '' && $val !== null) {
                    $flat[$question] = $val;
                }
            }

            $event = InboundEvent::create([
                'customer_id' => $account->customer_id,
                'lead_source_id' => $source->id,
                'source_type' => 'google_ads',
                'external_lead_id' => $externalId,
                'payload' => InboundEvent::trimPayload($submission),
                'headers' => ['sync' => 'google_ads_api'],
                'signature_valid' => true,
                'processing_status' => 'processed',
                'processed_at' => now(),
            ]);

            $shaped = Lead::shape($flat, $source->field_mapping);
            $meta = array_filter([
                'ads_customer_id' => $account->ads_customer_id,
                'campaign' => $submission['campaign'] ?? null,
                'ad_group' => $submission['adGroup'] ?? ($submission['ad_group'] ?? null),
                'lead_form' => $submission['leadForm'] ?? ($submission['lead_form'] ?? null),
                'gclid' => $submission['gclid'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');

            $submittedAt = null;
            $rawTime = $submission['submissionDateTime'] ?? ($submission['submission_date_time'] ?? null);
            if ($rawTime) {
                try {
                    $submittedAt = Carbon::parse((string) $rawTime);
                } catch (\Throwable) {
                    $submittedAt = now();
                }
            }

            Lead::ingest($source, $externalId, $shaped, $meta, $event->id, $submittedAt);
            $synced++;
        }

        $account->update([
            'last_synced_at' => now(),
            'last_error' => null,
        ]);

        return $synced;
    }
}
