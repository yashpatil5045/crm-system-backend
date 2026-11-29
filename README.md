# Lead Hub – Backend API

A multi-tenant lead aggregation backend built with **PHP 8.3+**, **Laravel 13**, **Laravel Sanctum**, and **MySQL 8**.  
Each **customer** (tenant company) connects multiple lead sources—either via OAuth connectors or dedicated webhook endpoints. Every inbound lead is logged, normalized into a single `leads` table with dynamic JSON fields preserved, and pushed to the customer's ERP/CRM via signed webhooks (`DeliverLeadJob`) or pulled on demand via the authenticated REST API.

---

## Supported Lead Sources

| Source | Integration Mode | Authentication / Verification | Key Behaviour |
|---|---|---|---|
| **Facebook / Instagram Lead Ads** | Connector (OAuth + Graph API + Webhook) | Encrypted `state`, `X-Hub-Signature-256` HMAC | Subscribes Page to `leadgen`, fetches full lead via Graph API after fast `200` ACK |
| **Google Ads Lead Forms** | Connector (OAuth + GAQL Sync) & Webhook | OAuth refresh token / `google_key` (`401` on mismatch) | 10-minute scheduled `googleAds:search` sync + instant webhook option |
| **IndiaMART** | Webhook (Push API) | 40-char random `inbound_token` | Parses `{CODE, STATUS, RESPONSE}` (single or list), normalizes Indian numbers to `+91...` |
| **Interakt (WhatsApp)** | Webhook | 40-char random `inbound_token` | Creates/updates lead on `type = message_received` keyed by phone digits; ignores status events |
| **Website / Landing Page Form** | Webhook (Public endpoint) | 40-char token + optional `allowed_origins` | Accepts JSON/form data, drops `_hp` honeypot bots silently, collects `utm_*` into `source_meta` |

---

## System Architecture

```mermaid
flowchart TB
    subgraph Providers["External Lead Providers"]
        FB["Meta / Facebook Lead Ads"]
        GA["Google Ads (API & Webhook)"]
        IM["IndiaMART Push API"]
        IK["Interakt WhatsApp"]
        WF["Website / Landing Forms"]
    end

    subgraph PublicAPI["Public Ingestion Layer (routes/api.php)"]
        FBHook["GET/POST /api/facebook/webhook"]
        GenericHook["POST /api/hook/{token} (throttle: 120/min)"]
        Callbacks["GET /api/facebook/callback & /api/google-ads/callback"]
    end

    subgraph Core["Controllers & Models (No Service Layer)"]
        FBCtrl["FacebookController::processLeadgen"]
        GACtrl["GoogleAdsController::syncAccount"]
        WHCtrl["WebhookController::process"]
        LeadModel["Lead::shape() -> Lead::phone() -> Lead::ingest()"]
    end

    subgraph Storage["MySQL 8 Database (Tenant-Scoped by customer_id)"]
        Events[("inbound_events")]
        Sources[("lead_sources")]
        Leads[("leads")]
        Dests[("destinations")]
        Delivs[("deliveries")]
    end

    subgraph Async["Queue & Scheduler"]
        Job["DeliverLeadJob (5 tries, backoff: 30s/2m/10m/30m)"]
        Cron["routes/console.php (10m Google sync + Daily PII cleanup)"]
    end

    subgraph CustomerSys["Customer Applications"]
        ERP["Customer CRM / ERP Webhook"]
        Dashboard["Frontend Dashboard / Pull API (auth:sanctum)"]
    end

    FB -->|"Webhook leadgen"| FBHook
    GA -->|"OAuth / GAQL"| GACtrl
    GA -->|"Webhook POST"| GenericHook
    IM -->|"Push API POST"| GenericHook
    IK -->|"Webhook POST"| GenericHook
    WF -->|"Form POST"| GenericHook

    FBHook -->|"afterResponse"| FBCtrl
    GenericHook --> WHCtrl
    Callbacks --> Core

    FBCtrl --> Events
    GACtrl --> Events
    WHCtrl --> Events

    FBCtrl --> LeadModel
    GACtrl --> LeadModel
    WHCtrl --> LeadModel

    LeadModel -->|"Update leads_count"| Sources
    LeadModel -->|"Idempotent updateOrCreate"| Leads
    LeadModel -->|"New lead -> deliver()"| Dests
    Dests --> Delivs
    Delivs -->|"Dispatch"| Job

    Cron -->|"Every 10 min"| GACtrl
    Cron -->|"Daily retention"| Events

    Job -->|"POST + X-LeadHub-Signature"| ERP
    Dashboard -->|"Bearer Token"| Core
    Core --> Storage
```

---

## Database Schema (ERD)

All tables are defined in a single migration ([`database/migrations/2026_11_29_000001_create_lead_hub_tables.php`](database/migrations/2026_11_29_000001_create_lead_hub_tables.php)). Sensitive credentials (`access_token`, `refresh_token`, `page_token`, `inbound_secret`, `signing_secret`, `destinations.auth`) use Laravel's `encrypted` casts.

```mermaid
erDiagram
    customers ||--o{ users : "has many"
    customers ||--o{ facebook_users : "owns"
    customers ||--o{ facebook_pages : "owns"
    customers ||--o{ google_ads_accounts : "owns"
    customers ||--o{ lead_sources : "configures"
    customers ||--o{ inbound_events : "receives"
    customers ||--o{ leads : "owns"
    customers ||--o{ destinations : "configures"
    customers ||--o{ deliveries : "tracks"

    facebook_users ||--o{ facebook_pages : "manages"
    facebook_pages ||--o{ lead_sources : "imports forms"
    google_ads_accounts ||--o{ lead_sources : "syncs forms"
    lead_sources ||--o{ inbound_events : "logs"
    lead_sources ||--o{ leads : "produces"
    inbound_events ||--o{ leads : "generates"
    leads ||--o{ deliveries : "dispatches"
    destinations ||--o{ deliveries : "receives"

    customers {
        bigint id PK
        string name
        string slug UK
        string status
    }

    users {
        bigint id PK
        bigint customer_id FK
        string name
        string email UK "nullable, CHECK email or mobile"
        string mobile UK "nullable, E.164"
        string password
        string status
        timestamp last_login_at
    }

    lead_sources {
        bigint id PK
        bigint customer_id FK
        string source_type "facebook|google_ads|indiamart|interakt|webform"
        string integration_mode "connector|webhook"
        string name
        string external_id
        string inbound_token UK "40-char random token"
        text inbound_secret "encrypted"
        json field_mapping
        json config
        boolean is_active
        bigint leads_count
    }

    inbound_events {
        bigint id PK
        bigint customer_id FK
        bigint lead_source_id FK
        string source_type
        string external_lead_id
        json payload
        json headers
        boolean signature_valid
        string processing_status "received|processed|failed|ignored"
        text processing_error
    }

    leads {
        bigint id PK
        bigint customer_id FK
        bigint lead_source_id FK
        bigint inbound_event_id FK
        string source_type
        string external_lead_id "UK with customer_id + source_type"
        string name
        string email
        string phone_e164
        string stage "Default: New"
        json data "All dynamic fields preserved"
        json source_meta
    }

    destinations {
        bigint id PK
        bigint customer_id FK
        string type "webhook"
        string name
        string url
        text auth "encrypted array"
        text signing_secret "encrypted"
        json filters "source_type filter"
        boolean is_active
    }

    deliveries {
        bigint id PK
        bigint customer_id FK
        bigint lead_id FK
        bigint destination_id FK
        string status "pending|success|failed|dead"
        int attempts
        smallint http_status
        text response_body
        text error
    }
```

---

## Lead Ingestion & Normalization Flowchart

Every inbound lead—whether from a webhook or an OAuth connector—passes through the same normalization pipeline (`Lead::shape()`, `Lead::phone()`, `Lead::ingest()`):

```mermaid
flowchart TD
    Start["Inbound Request or Synced Record"] --> FindSource{"Active LeadSource found?"}
    FindSource -->|"No"| Ret404["Return 404 / Mark Failed"]
    FindSource -->|"Yes"| VerifyAuth{"Provider Auth Check"}

    VerifyAuth -->|"Meta bad X-Hub-Signature-256"| Ret403["Return 403"]
    VerifyAuth -->|"Google bad google_key"| LogFail401["Log failed InboundEvent -> Return 401"]
    VerifyAuth -->|"Valid or Token-Auth"| SaveEvent["Create InboundEvent (status: received)"]

    SaveEvent --> SourceCheck{"Provider Rules"}
    SourceCheck -->|"Webform _hp filled"| MarkIgnored["Mark ignored -> Return 200"]
    SourceCheck -->|"Interakt != message_received"| MarkIgnored
    SourceCheck -->|"Webform missing email & phone"| MarkFail422["Mark failed -> Return 422"]
    SourceCheck -->|"IndiaMART invalid RESPONSE"| MarkFail422
    SourceCheck -->|"Valid Lead Data"| Shape["Lead::shape(flat, field_mapping)"]

    Shape --> ApplyMap["Apply source_key -> target_key mapping"]
    ApplyMap --> Aliases["Match name, email, phone aliases (case-insensitive)"]
    Aliases --> PhoneNorm["Lead::phone(): 10 digits -> +91..., 12 digits 91... -> +91..., else +digits"]
    PhoneNorm --> KeepData["Keep all original + mapped fields in data JSON"]

    KeepData --> Ingest["Lead::ingest(): updateOrCreate on (customer_id, source_type, external_lead_id)"]
    Ingest --> IsNew{"wasRecentlyCreated?"}

    IsNew -->|"Yes"| IncCount["Increment leads_count & call Lead::deliver()"]
    IsNew -->|"No (Duplicate / Re-ingest)"| SkipDeliver["Update lead fields, preserve stage, skip delivery"]

    IncCount --> FilterDest["Match active Destinations (filters.source_type)"]
    FilterDest --> QueueJob["Create Delivery (pending) & dispatch DeliverLeadJob"]
    QueueJob --> MarkDone["Mark InboundEvent processed -> Return 200"]
    SkipDeliver --> MarkDone
```

---

## Provider Integration Flows

### 1. Facebook / Instagram Lead Ads (Connector)

```mermaid
sequenceDiagram
    actor User
    participant API as Lead Hub API
    participant Meta as Meta OAuth & Graph API
    participant Queue as After-Response / DB

    User->>API: GET /api/facebook/connect
    API-->>User: { url } with encrypted state (15m TTL)
    User->>Meta: Authorize Lead Ads scopes
    Meta->>API: GET /api/facebook/callback?code=...&state=...
    API->>Meta: Exchange code -> short token -> long-lived token
    API->>Meta: GET /me & /me/accounts
    API->>Queue: Upsert facebook_users & facebook_pages
    API-->>User: Redirect /connections?connected=facebook

    User->>API: POST /api/facebook/pages/{id}/connect
    API->>Meta: POST /{page_id}/subscribed_apps (subscribed_fields=leadgen)
    API->>Meta: GET /{page_id}/leadgen_forms -> upsert lead_sources

    Meta->>API: POST /api/facebook/webhook (X-Hub-Signature-256)
    API->>Queue: Store InboundEvent (received)
    API-->>Meta: HTTP 200 OK (immediate)
    Queue->>Meta: GET /{leadgen_id}?access_token={page_token}
    Queue->>Queue: Lead::shape() -> Lead::ingest() -> DeliverLeadJob
```

### 2. Google Ads (OAuth Sync + Optional Webhook)

```mermaid
sequenceDiagram
    participant Cron as Scheduler (Every 10 min)
    participant API as GoogleAdsController
    participant GAds as Google Ads API

    Cron->>API: syncAllActive()
    loop Each active GoogleAdsAccount
        API->>API: ensureAccessToken() via refresh_token
        API->>GAds: POST /customers/{id}/googleAds:search (GAQL lead_form_submission_data)
        GAds-->>API: Submission rows (fields + custom questions)
        API->>API: Create InboundEvent -> Lead::shape() -> Lead::ingest()
    end
```

---

## Outbound Webhook Delivery & Retry Lifecycle

When a new lead is ingested, `Lead::deliver()` creates a `deliveries` record for every active destination matching `filters.source_type` and dispatches `DeliverLeadJob`:

- **Payload**: `{"event": "lead.created", "lead": { ...Lead::toPayload() }}`
- **Signature Header**: `X-LeadHub-Signature: sha256=<HMAC-SHA256 of JSON body using destination signing_secret>`
- **Retry Policy**: `5` attempts total with backoff intervals of **30s**, **2m**, **10m**, and **30m**.

```mermaid
stateDiagram-v2
    [*] --> pending : Lead::deliver() creates Delivery
    pending --> success : HTTP 2xx response
    pending --> failed : HTTP non-2xx or network error (attempt < 5)
    failed --> pending : Queue retry backoff (30s, 2m, 10m, 30m)
    failed --> dead : Max attempts exhausted (attempt >= 5)
    dead --> pending : POST /api/logs/deliveries/{id}/retry
    failed --> pending : POST /api/logs/deliveries/{id}/retry
    success --> [*]
```

---

## Codebase Structure

This codebase intentionally keeps business logic inside **Controllers** and **Models** (no extra service, repository, or action classes), with **`DeliverLeadJob`** as the sole queued job class:

```text
app/
├── Http/Controllers/
│   ├── AuthController.php        # Register/login (email or mobile), me, logout
│   ├── StatsController.php       # Dashboard totals, 30-day breakdown, recent leads
│   ├── LeadController.php        # Lead list filters, detail, stage/field updates
│   ├── SourceController.php      # Webhook source CRUD & field_mapping/config
│   ├── FacebookController.php    # Meta OAuth, Page subscription, form sync, leadgen webhook
│   ├── GoogleAdsController.php   # Google OAuth, account toggle/sync, GAQL ingestion
│   ├── WebhookController.php     # Public /hook/{token} receiver & replay processor
│   ├── DestinationController.php # Outbound webhook CRUD & test ping
│   └── LogsController.php        # Inbound events, deliveries, retry & replay
├── Jobs/
│   └── DeliverLeadJob.php        # Signed outbound HTTP delivery with retry/backoff
└── Models/
    ├── Customer.php
    ├── User.php
    ├── FacebookUser.php
    ├── FacebookPage.php
    ├── GoogleAdsAccount.php
    ├── LeadSource.php
    ├── InboundEvent.php
    ├── Lead.php
    ├── Destination.php
    └── Delivery.php
config/
└── leadhub.php                   # Central config for Meta, Google, delivery & retention
database/migrations/
└── 2026_11_29_000001_create_lead_hub_tables.php
routes/
├── api.php                       # 34 public and auth:sanctum API endpoints
└── console.php                   # 10-min Google Ads sync + daily PII retention cleanup
```

---

## API Endpoints (`routes/api.php`)

### Public Routes

| Method | Endpoint | Handler | Notes |
|---|---|---|---|
| `POST` | `/api/auth/register` | `AuthController@register` | `throttle:30,1`; requires `company`, `name`, `password`, and `email` or `mobile` |
| `POST` | `/api/auth/login` | `AuthController@login` | `throttle:30,1`; login via `identifier` (email or mobile) + `password` |
| `GET` | `/api/facebook/callback` | `FacebookController@callback` | Exchanges Meta OAuth code and upserts Pages |
| `GET`, `POST` | `/api/facebook/webhook` | `FacebookController@webhook` | Challenge verification (`GET`) and signed `leadgen` ingestion (`POST`) |
| `GET` | `/api/google-ads/callback` | `GoogleAdsController@callback` | Exchanges Google OAuth code and lists accessible Ads accounts |
| `POST` | `/api/hook/{token}` | `WebhookController@receive` | `throttle:120,1`; handles `webform`, `indiamart`, `interakt`, `google_ads` |

### Authenticated Routes (`Authorization: Bearer <token>`)

| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/api/auth/me` | Current user with `customer` |
| `POST` | `/api/auth/logout` | Revoke current Sanctum token |
| `GET` | `/api/stats` | Totals, today, last 30 days by `source_type`, failed deliveries, 8 recent leads |
| `GET` | `/api/leads` | Paginated leads; filters: `q`, `source_type`, `stage`, `from`, `to`, `per_page` |
| `GET`, `PATCH` | `/api/leads/{id}` | Lead detail (with deliveries) and updates (`stage`, `name`, `email`, `phone`, `data`) |
| `GET`, `POST`, `PATCH`, `DELETE` | `/api/sources` | Webhook source CRUD (`webform`, `indiamart`, `interakt`, `google_ads`) |
| `GET` | `/api/facebook/connect` | Returns Meta OAuth `{ url }` |
| `GET` | `/api/facebook/pages` | List connected Pages with `sources_count` |
| `POST` | `/api/facebook/pages/{id}/connect` | Subscribe Page to `leadgen` and import Instant Forms |
| `POST` | `/api/facebook/pages/{id}/sync-forms` | Re-sync Page Instant Forms into `lead_sources` |
| `DELETE` | `/api/facebook/pages/{id}` | Unsubscribe Page and deactivate its sources |
| `GET` | `/api/google-ads/connect` | Returns Google OAuth `{ url }` |
| `GET` | `/api/google-ads/accounts` | List accessible Google Ads accounts |
| `POST` | `/api/google-ads/accounts/{id}/toggle` | Enable or disable scheduled sync |
| `POST` | `/api/google-ads/accounts/{id}/sync` | Trigger immediate GAQL lead sync |
| `GET`, `POST`, `PATCH`, `DELETE` | `/api/destinations` | Outbound webhook destination CRUD |
| `POST` | `/api/destinations/{id}/test` | Send signed `lead.test` sample webhook |
| `GET` | `/api/logs/events` | Paginated inbound events (`status`, `source_type` filters) |
| `GET` | `/api/logs/deliveries` | Paginated deliveries (`status`, `source_type` filters) |
| `POST` | `/api/logs/deliveries/{id}/retry` | Re-queue failed/dead delivery |
| `POST` | `/api/logs/events/{id}/replay` | Re-process inbound event |

---

## Local Setup & Running

> Ensure **PHP 8.3+** is used (if multiple PHP versions are installed on Windows, invoke `C:\php83\php.exe`).

```bash
composer install
cp .env.example .env          # Configure DB, Meta, and Google Ads credentials
php artisan key:generate
php artisan migrate
```

Run the API server, queue worker, and scheduler in separate terminals:

```bash
php artisan serve             # http://localhost:8000
php artisan queue:work        # Or set QUEUE_CONNECTION=sync in local .env
php artisan schedule:work     # Runs Google Ads sync every 10 min & daily retention cleanup
```

---

## Testing

The feature test suite in [`tests/Feature/LeadHubTest.php`](tests/Feature/LeadHubTest.php) covers registration/login (email & mobile), webform idempotency/honeypot/mapping, IndiaMART & Interakt webhooks, Google Ads webhook key validation & GAQL sync, Facebook signature & `leadgen` processing, outbound `X-LeadHub-Signature` delivery/failure/dead/retry, and strict cross-tenant `404` isolation.

```bash
php artisan test
```
