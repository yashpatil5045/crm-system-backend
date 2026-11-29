<?php

namespace Tests\Feature;

use App\Http\Controllers\FacebookController;
use App\Jobs\DeliverLeadJob;
use App\Models\Delivery;
use App\Models\Destination;
use App\Models\FacebookPage;
use App\Models\GoogleAdsAccount;
use App\Models\InboundEvent;
use App\Models\Lead;
use App\Models\LeadSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LeadHubTest extends TestCase
{
    use RefreshDatabase;

    private function apiWithToken(string $token): self
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($token);
    }

    private function registerCustomer(array $overrides = []): array
    {
        $payload = array_merge([
            'company' => 'Acme Corp',
            'name' => 'Jane Doe',
            'email' => 'jane@acme.test',
            'password' => 'secret123',
        ], $overrides);

        $res = $this->postJson('/api/auth/register', $payload);
        $res->assertStatus(201);

        return $res->json();
    }

    public function test_acceptance_1_register_and_login_with_email_or_mobile(): void
    {
        // Reject when neither email nor mobile is supplied
        $this->postJson('/api/auth/register', [
            'company' => 'NoContact Co',
            'name' => 'Bob',
            'password' => 'secret123',
        ])->assertStatus(422);

        // Register with email only and login with email
        $emailAuth = $this->registerCustomer([
            'company' => 'Alpha Co',
            'name' => 'Alice',
            'email' => 'alice@alpha.test',
        ]);
        $this->assertNotEmpty($emailAuth['token']);
        $this->assertEquals('Alpha Co', $emailAuth['user']['customer']['name']);

        $this->postJson('/api/auth/login', [
            'identifier' => 'alice@alpha.test',
            'password' => 'secret123',
        ])->assertOk()->assertJsonStructure(['token', 'user' => ['customer']]);

        // Register with mobile only and login with mobile (10-digit normalized to +91...)
        $mobileAuth = $this->registerCustomer([
            'company' => 'Beta Co',
            'name' => 'Raj',
            'email' => null,
            'mobile' => '9876543210',
        ]);
        $this->assertEquals('+919876543210', $mobileAuth['user']['mobile']);

        $loginRes = $this->postJson('/api/auth/login', [
            'identifier' => '9876543210',
            'password' => 'secret123',
        ])->assertOk();

        $token = $loginRes->json('token');

        $this->withToken($token)
            ->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.customer.name', 'Beta Co');

        $this->withToken($token)
            ->postJson('/api/auth/logout')
            ->assertOk();
    }

    public function test_acceptance_2_webform_idempotency_honeypot_validation_and_mapping(): void
    {
        $auth = $this->registerCustomer();
        $token = $auth['token'];

        $sourceRes = $this->withToken($token)->postJson('/api/sources', [
            'source_type' => 'webform',
            'name' => 'Main Landing Page',
            'field_mapping' => [
                'client_full_name' => 'name',
                'contact_mail' => 'email',
                'mobile_no' => 'phone',
            ],
        ])->assertStatus(201);

        $webhookToken = $sourceRes->json('inbound_token');
        $this->assertEquals(40, strlen($webhookToken));
        $this->assertStringEndsWith('/api/hook/'.$webhookToken, $sourceRes->json('webhook_url'));

        // Honeypot filled -> ignored silently with 200
        $this->postJson('/api/hook/'.$webhookToken, [
            '_hp' => 'bot-value',
            'client_full_name' => 'Bot User',
            'contact_mail' => 'bot@spam.test',
        ])->assertOk()->assertJsonPath('status', 'ignored');
        $this->assertEquals(0, Lead::count());

        // Missing email and phone -> 422
        $this->postJson('/api/hook/'.$webhookToken, [
            'client_full_name' => 'No Contact',
        ])->assertStatus(422);

        // First submission with _id
        $this->postJson('/api/hook/'.$webhookToken, [
            '_id' => 'sub-1001',
            '_url' => 'https://example.com/landing',
            '_ref' => 'https://google.com',
            'utm_source' => 'google',
            'utm_campaign' => 'spring',
            'client_full_name' => 'Rohan Sharma',
            'contact_mail' => 'rohan@example.com',
            'mobile_no' => '9811122233',
            'budget' => '5L',
        ])->assertOk()->assertJsonPath('status', 'processed');

        $this->assertEquals(1, Lead::count());
        $lead = Lead::first();
        $this->assertEquals('Rohan Sharma', $lead->name);
        $this->assertEquals('rohan@example.com', $lead->email);
        $this->assertEquals('+919811122233', $lead->phone_e164);
        $this->assertEquals('5L', $lead->data['budget']);
        $this->assertEquals('google', $lead->source_meta['utm_source']);
        $this->assertEquals(1, $lead->source->leads_count);

        // Second submission with same _id -> updates existing lead, no duplicate
        $this->postJson('/api/hook/'.$webhookToken, [
            '_id' => 'sub-1001',
            'client_full_name' => 'Rohan S. Sharma',
            'contact_mail' => 'rohan@example.com',
            'mobile_no' => '9811122233',
            'budget' => '10L',
        ])->assertOk();

        $this->assertEquals(1, Lead::count());
        $lead->refresh();
        $this->assertEquals('Rohan S. Sharma', $lead->name);
        $this->assertEquals('10L', $lead->data['budget']);
        $this->assertEquals(1, $lead->source->leads_count);
    }

    public function test_acceptance_3_indiamart_webhook_normalizes_phone_and_meta(): void
    {
        $auth = $this->registerCustomer();
        $source = $this->withToken($auth['token'])->postJson('/api/sources', [
            'source_type' => 'indiamart',
            'name' => 'IndiaMART Push',
        ])->assertStatus(201)->json();

        // Invalid payload returns 422
        $this->postJson('/api/hook/'.$source['inbound_token'], [
            'CODE' => 200,
            'STATUS' => 'SUCCESS',
        ])->assertStatus(422);

        $this->postJson('/api/hook/'.$source['inbound_token'], [
            'CODE' => 200,
            'STATUS' => 'SUCCESS',
            'RESPONSE' => [
                'UNIQUE_QUERY_ID' => 'IM-998877',
                'QUERY_TYPE' => 'W',
                'QUERY_TIME' => '2026-11-29 14:20:00',
                'SENDER_NAME' => 'Priya Patel',
                'SENDER_MOBILE' => '9988776655',
                'SENDER_EMAIL' => 'priya@buyer.in',
                'SUBJECT' => 'Requirement for Steel Pipes',
                'SENDER_COMPANY' => 'Patel Infra',
                'SENDER_CITY' => 'Ahmedabad',
                'SENDER_STATE' => 'Gujarat',
                'QUERY_PRODUCT_NAME' => 'SS 304 Pipe',
                'QUERY_MCAT_NAME' => 'Stainless Steel Pipes',
                'QUERY_MESSAGE' => 'Need 500 units urgently',
            ],
        ])->assertOk()->assertJsonPath('status', 'processed');

        $lead = Lead::first();
        $this->assertNotNull($lead);
        $this->assertEquals('indiamart', $lead->source_type);
        $this->assertEquals('IM-998877', $lead->external_lead_id);
        $this->assertEquals('+919988776655', $lead->phone_e164);
        $this->assertEquals('Ahmedabad', $lead->source_meta['city']);
        $this->assertEquals('SS 304 Pipe', $lead->source_meta['product']);
    }

    public function test_acceptance_4_interakt_message_received_creates_lead_and_other_events_are_ignored(): void
    {
        $auth = $this->registerCustomer();
        $source = $this->withToken($auth['token'])->postJson('/api/sources', [
            'source_type' => 'interakt',
            'name' => 'WhatsApp Business',
        ])->assertStatus(201)->json();

        // message_api_sent -> ignored (200)
        $this->postJson('/api/hook/'.$source['inbound_token'], [
            'type' => 'message_api_sent',
            'data' => [
                'customer' => ['country_code' => '+91', 'phone_number' => '9822334455'],
            ],
        ])->assertOk()->assertJsonPath('status', 'ignored');

        $this->assertEquals(0, Lead::count());
        $this->assertEquals('ignored', InboundEvent::first()->processing_status);

        // message_received -> lead created
        $this->postJson('/api/hook/'.$source['inbound_token'], [
            'type' => 'message_received',
            'data' => [
                'customer' => [
                    'id' => 'cust-1',
                    'country_code' => '+91',
                    'phone_number' => '9822334455',
                    'traits' => [
                        'name' => 'Vikram Rao',
                        'email' => 'vikram@rao.in',
                    ],
                ],
                'message' => [
                    'id' => 'msg-1',
                    'message' => 'Hi, interested in CRM pricing',
                ],
            ],
        ])->assertOk()->assertJsonPath('status', 'processed');

        $this->assertEquals(1, Lead::count());
        $lead = Lead::first();
        $this->assertEquals('interakt', $lead->source_type);
        $this->assertEquals('919822334455', $lead->external_lead_id);
        $this->assertEquals('+919822334455', $lead->phone_e164);
        $this->assertEquals('Hi, interested in CRM pricing', $lead->data['last_message']);
    }

    public function test_acceptance_5_google_ads_webhook_key_validation_and_connector_sync(): void
    {
        $auth = $this->registerCustomer();
        $source = $this->withToken($auth['token'])->postJson('/api/sources', [
            'source_type' => 'google_ads',
            'name' => 'Google Search Lead Form',
            'inbound_secret' => 'my-google-secret',
        ])->assertStatus(201)->json();

        // Wrong google_key -> 401
        $this->postJson('/api/hook/'.$source['inbound_token'], [
            'lead_id' => 'glead-1',
            'google_key' => 'wrong-key',
            'user_column_data' => [
                ['column_id' => 'FULL_NAME', 'string_value' => 'Neha Gupta'],
            ],
        ])->assertStatus(401);

        $this->assertEquals(0, Lead::count());

        // Right google_key -> 200 & lead created
        $this->postJson('/api/hook/'.$source['inbound_token'], [
            'lead_id' => 'glead-1',
            'google_key' => 'my-google-secret',
            'form_id' => 'form-99',
            'campaign_id' => 'camp-5',
            'user_column_data' => [
                ['column_id' => 'FULL_NAME', 'string_value' => 'Neha Gupta'],
                ['column_id' => 'EMAIL', 'string_value' => 'neha@gupta.in'],
                ['column_id' => 'PHONE_NUMBER', 'string_value' => '9123456789'],
            ],
        ])->assertOk()->assertJsonPath('status', 'processed');

        $this->assertEquals(1, Lead::count());
        $this->assertEquals('+919123456789', Lead::first()->phone_e164);

        // Connector sync test
        $customerId = $auth['user']['customer_id'];
        $account = GoogleAdsAccount::create([
            'customer_id' => $customerId,
            'ads_customer_id' => '1234567890',
            'name' => 'Main Ads Account',
            'refresh_token' => 'refresh-tok',
            'access_token' => 'valid-access-tok',
            'token_expires_at' => now()->addHour(),
            'is_active' => false,
        ]);

        // Toggle active
        $this->withToken($auth['token'])
            ->postJson("/api/google-ads/accounts/{$account->id}/toggle")
            ->assertOk()
            ->assertJsonPath('is_active', true);

        Http::fake([
            'https://googleads.googleapis.com/*' => Http::response([
                'results' => [
                    [
                        'leadFormSubmissionData' => [
                            'id' => 'ga-sub-1',
                            'campaign' => 'customers/1234567890/campaigns/11',
                            'leadForm' => 'customers/1234567890/leadForms/22',
                            'submissionDateTime' => '2026-11-29 12:00:00',
                            'leadFormSubmissionFields' => [
                                ['fieldType' => 'FULL_NAME', 'fieldValue' => 'Arjun Mehta'],
                                ['fieldType' => 'PHONE_NUMBER', 'fieldValue' => '9000011111'],
                            ],
                            'customLeadFormSubmissionFields' => [
                                ['questionText' => 'City', 'fieldValue' => 'Mumbai'],
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->withToken($auth['token'])
            ->postJson("/api/google-ads/accounts/{$account->id}/sync")
            ->assertOk()
            ->assertJsonPath('leads_synced', 1);

        $this->assertDatabaseHas('leads', [
            'customer_id' => $customerId,
            'source_type' => 'google_ads',
            'external_lead_id' => 'ga-sub-1',
            'name' => 'Arjun Mehta',
            'phone_e164' => '+919000011111',
        ]);
    }

    public function test_acceptance_6_facebook_webhook_signature_leadgen_and_oauth(): void
    {
        config([
            'leadhub.meta.app_id' => 'app-123',
            'leadhub.meta.app_secret' => 'meta-secret-xyz',
            'leadhub.meta.webhook_verify_token' => 'verify-token-abc',
        ]);

        // Webhook GET challenge verification
        $this->get('/api/facebook/webhook?hub_mode=subscribe&hub_verify_token=verify-token-abc&hub_challenge=challenge-999')
            ->assertOk()
            ->assertSee('challenge-999');

        $this->get('/api/facebook/webhook?hub_mode=subscribe&hub_verify_token=wrong&hub_challenge=challenge-999')
            ->assertStatus(403);

        $auth = $this->registerCustomer();
        $customerId = $auth['user']['customer_id'];

        $page = FacebookPage::create([
            'customer_id' => $customerId,
            'page_id' => 'pg-111',
            'name' => 'Acme FB Page',
            'page_token' => 'secret-page-token',
            'is_subscribed' => true,
            'is_active' => true,
        ]);

        // Ensure page_token is hidden in JSON
        $this->withToken($auth['token'])
            ->getJson('/api/facebook/pages')
            ->assertOk()
            ->assertJsonMissing(['page_token' => 'secret-page-token']);

        $payload = json_encode([
            'object' => 'page',
            'entry' => [
                [
                    'id' => 'pg-111',
                    'changes' => [
                        [
                            'field' => 'leadgen',
                            'value' => [
                                'leadgen_id' => 'fb-lead-777',
                                'page_id' => 'pg-111',
                                'form_id' => 'fb-form-88',
                                'ad_id' => 'fb-ad-55',
                                'created_time' => 1795950000,
                            ],
                        ],
                    ],
                ],
            ],
        ]);

        // Bad signature -> 403
        $this->call('POST', '/api/facebook/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256=bad',
        ], $payload)->assertStatus(403);

        Http::fake([
            'https://graph.facebook.com/*/fb-lead-777*' => Http::response([
                'id' => 'fb-lead-777',
                'form_id' => 'fb-form-88',
                'field_data' => [
                    ['name' => 'full_name', 'values' => ['Kavita Joshi']],
                    ['name' => 'email', 'values' => ['kavita@fb.test']],
                    ['name' => 'phone_number', 'values' => ['9898989898']],
                ],
            ], 200),
        ]);

        $sig = 'sha256='.hash_hmac('sha256', $payload, 'meta-secret-xyz');
        $this->call('POST', '/api/facebook/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_HUB_SIGNATURE_256' => $sig,
        ], $payload)->assertOk();

        // Manually invoke processLeadgen if afterResponse didn't fire in test transport, and assert processed
        $event = InboundEvent::where('external_lead_id', 'fb-lead-777')->first();
        $this->assertNotNull($event);
        FacebookController::processLeadgen($event->id);

        $this->assertDatabaseHas('leads', [
            'customer_id' => $customerId,
            'source_type' => 'facebook',
            'external_lead_id' => 'fb-lead-777',
            'name' => 'Kavita Joshi',
            'phone_e164' => '+919898989898',
        ]);

        // OAuth connect URL returns encrypted state
        $connectRes = $this->withToken($auth['token'])
            ->getJson('/api/facebook/connect')
            ->assertOk();
        $this->assertStringContainsString('facebook.com', $connectRes->json('url'));
    }

    public function test_acceptance_7_destination_delivery_failure_dead_state_and_manual_retry(): void
    {
        $auth = $this->registerCustomer();
        $token = $auth['token'];

        $source = $this->withToken($token)->postJson('/api/sources', [
            'source_type' => 'webform',
            'name' => 'Site Form',
        ])->assertStatus(201)->json();

        $destRes = $this->withToken($token)->postJson('/api/destinations', [
            'name' => 'Customer CRM',
            'url' => 'https://crm.example.test/webhook',
            'auth' => ['Authorization' => 'Bearer crm-key'],
            'filters' => ['source_type' => ['webform']],
        ])->assertStatus(201);

        $destinationId = $destRes->json('id');
        $signingSecret = $destRes->json('signing_secret');
        $this->assertNotEmpty($signingSecret);

        // Remote returns 500 first, then 200 on retry and test
        Http::fake([
            'https://crm.example.test/webhook' => Http::sequence()
                ->push('Server Error', 500)
                ->push(['ok' => true], 200)
                ->push(['ok' => true], 200),
        ]);

        $this->postJson('/api/hook/'.$source['inbound_token'], [
            '_id' => 'deliv-1',
            'name' => 'Delivery Lead',
            'email' => 'deliv@example.com',
        ])->assertOk();

        $delivery = Delivery::first();
        $this->assertNotNull($delivery);
        $this->assertEquals('failed', $delivery->status);
        $this->assertEquals(500, $delivery->http_status);

        // Verify X-LeadHub-Signature on the outbound request
        Http::assertSent(function ($request) use ($signingSecret) {
            $sig = $request->header('X-LeadHub-Signature')[0] ?? '';
            $expected = 'sha256='.hash_hmac('sha256', $request->body(), $signingSecret);

            return hash_equals($expected, $sig)
                && ($request->header('Authorization')[0] ?? '') === 'Bearer crm-key';
        });

        // Simulate final attempt exhaustion -> dead
        $job = new DeliverLeadJob($delivery->id);
        $job->failed(new \RuntimeException('HTTP 500'));
        $this->assertEquals('dead', $delivery->fresh()->status);

        // Now remote recovers with 200 -> manual retry button works
        $this->apiWithToken($token)
            ->postJson("/api/logs/deliveries/{$delivery->id}/retry")
            ->assertOk()
            ->assertJsonPath('delivery.status', 'success')
            ->assertJsonPath('delivery.http_status', 200);

        // Test destination test endpoint
        $this->apiWithToken($token)
            ->postJson("/api/destinations/{$destinationId}/test")
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('http_status', 200);
    }

    public function test_tenant_isolation_stats_filters_and_replay(): void
    {
        $authA = $this->registerCustomer(['company' => 'Tenant A', 'email' => 'a@test.com']);
        $authB = $this->registerCustomer(['company' => 'Tenant B', 'email' => 'b@test.com']);

        $sourceA = $this->apiWithToken($authA['token'])->postJson('/api/sources', [
            'source_type' => 'webform',
            'name' => 'A Form',
        ])->assertStatus(201)->json();

        $this->postJson('/api/hook/'.$sourceA['inbound_token'], [
            '_id' => 'a-1',
            'name' => 'Lead A',
            'phone' => '9876500001',
        ])->assertOk();

        $leadA = Lead::first();

        // Tenant B gets 404 on Tenant A's lead, source, and stats show 0
        $this->apiWithToken($authB['token'])->getJson("/api/leads/{$leadA->id}")->assertStatus(404);
        $this->apiWithToken($authB['token'])->patchJson("/api/leads/{$leadA->id}", ['stage' => 'Won'])->assertStatus(404);
        $this->apiWithToken($authB['token'])->deleteJson("/api/sources/{$sourceA['id']}")->assertStatus(404);
        $this->apiWithToken($authB['token'])->getJson('/api/stats')->assertOk()->assertJsonPath('total_leads', 0);

        // Tenant A updates stage & searches leads
        $this->apiWithToken($authA['token'])
            ->patchJson("/api/leads/{$leadA->id}", ['stage' => 'Qualified'])
            ->assertOk()
            ->assertJsonPath('stage', 'Qualified');

        $this->apiWithToken($authA['token'])
            ->getJson('/api/leads?q=Lead+A&stage=Qualified')
            ->assertOk()
            ->assertJsonPath('total', 1);

        $this->apiWithToken($authA['token'])
            ->getJson('/api/stats')
            ->assertOk()
            ->assertJsonPath('total_leads', 1)
            ->assertJsonPath('sources_count', 1);

        $event = InboundEvent::first();
        $this->apiWithToken($authA['token'])
            ->postJson("/api/logs/events/{$event->id}/replay")
            ->assertOk()
            ->assertJsonPath('event.processing_status', 'processed');
    }
}
