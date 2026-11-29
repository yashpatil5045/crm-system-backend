<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('status', 32)->default('active');
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('customer_id')
                ->nullable()
                ->after('id')
                ->constrained('customers')
                ->cascadeOnDelete();
            $table->string('email')->nullable()->change();
            $table->string('mobile', 32)->nullable()->unique()->after('email');
            $table->string('status', 32)->default('active')->after('password');
            $table->timestamp('last_login_at')->nullable()->after('status');
        });

        DB::statement('ALTER TABLE users ADD CONSTRAINT users_email_or_mobile_check CHECK (email IS NOT NULL OR mobile IS NOT NULL)');

        Schema::create('facebook_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('fb_user_id', 64);
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->text('access_token');
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamps();

            $table->unique(['customer_id', 'fb_user_id']);
        });

        Schema::create('facebook_pages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('facebook_user_id')->nullable()->constrained('facebook_users')->nullOnDelete();
            $table->string('page_id', 64);
            $table->string('name');
            $table->string('page_url', 500)->nullable();
            $table->text('page_token')->nullable();
            $table->boolean('is_subscribed')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['customer_id', 'page_id']);
        });

        Schema::create('google_ads_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('ads_customer_id', 64);
            $table->string('name')->nullable();
            $table->string('login_customer_id', 64)->nullable();
            $table->text('refresh_token')->nullable();
            $table->text('access_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->boolean('is_active')->default(false);
            $table->timestamp('last_synced_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['customer_id', 'ads_customer_id']);
        });

        Schema::create('lead_sources', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('source_type', 32);
            $table->string('integration_mode', 32);
            $table->string('name');
            $table->string('external_id', 128)->nullable();
            $table->foreignId('facebook_page_id')->nullable()->constrained('facebook_pages')->nullOnDelete();
            $table->foreignId('google_ads_account_id')->nullable()->constrained('google_ads_accounts')->nullOnDelete();
            $table->string('inbound_token', 64)->nullable()->unique();
            $table->text('inbound_secret')->nullable();
            $table->json('field_mapping')->nullable();
            $table->json('config')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('leads_count')->default(0);
            $table->timestamp('last_lead_at')->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'source_type']);
            $table->index(['customer_id', 'external_id']);
        });

        Schema::create('inbound_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->cascadeOnDelete();
            $table->foreignId('lead_source_id')->nullable()->constrained('lead_sources')->nullOnDelete();
            $table->string('source_type', 32);
            $table->string('external_lead_id', 191)->nullable();
            $table->json('payload')->nullable();
            $table->json('headers')->nullable();
            $table->boolean('signature_valid')->nullable();
            $table->string('processing_status', 32)->default('received');
            $table->text('processing_error')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'processing_status']);
            $table->index(['customer_id', 'source_type']);
            $table->index('created_at');
        });

        Schema::create('leads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('lead_source_id')->nullable()->constrained('lead_sources')->nullOnDelete();
            $table->foreignId('inbound_event_id')->nullable()->constrained('inbound_events')->nullOnDelete();
            $table->string('source_type', 32);
            $table->string('external_lead_id', 191);
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone_e164', 32)->nullable();
            $table->string('stage', 32)->default('New');
            $table->json('data')->nullable();
            $table->json('source_meta')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->unique(['customer_id', 'source_type', 'external_lead_id'], 'leads_unique_external_key');
            $table->index(['customer_id', 'stage']);
            $table->index(['customer_id', 'created_at']);
        });

        Schema::create('destinations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->string('type', 32)->default('webhook');
            $table->string('name');
            $table->string('url', 1000);
            $table->text('auth')->nullable();
            $table->text('signing_secret');
            $table->json('filters')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['customer_id', 'is_active']);
        });

        Schema::create('deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
            $table->foreignId('lead_id')->constrained('leads')->cascadeOnDelete();
            $table->foreignId('destination_id')->constrained('destinations')->cascadeOnDelete();
            $table->string('status', 32)->default('pending');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->text('response_body')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'status']);
            $table->index('lead_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deliveries');
        Schema::dropIfExists('destinations');
        Schema::dropIfExists('leads');
        Schema::dropIfExists('inbound_events');
        Schema::dropIfExists('lead_sources');
        Schema::dropIfExists('google_ads_accounts');
        Schema::dropIfExists('facebook_pages');
        Schema::dropIfExists('facebook_users');

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE users DROP CHECK users_email_or_mobile_check');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('customer_id');
            $table->dropUnique(['mobile']);
            $table->dropColumn(['mobile', 'status', 'last_login_at']);
        });

        Schema::dropIfExists('customers');
    }
};
