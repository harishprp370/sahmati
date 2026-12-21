<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Tables from spec/data-model.md (spec v0.1).
return new class extends Migration
{
    private function t(string $name): string
    {
        return config('sahmati.table_prefix', 'sahmati_').$name;
    }

    private function tenant(Blueprint $table): void
    {
        if (config('sahmati.tenancy.enabled')) {
            $table->string(config('sahmati.tenancy.column', 'tenant_id'))->index();
        }
    }

    private function principal(Blueprint $table): void
    {
        $table->string('principal_type');
        $table->string('principal_id');
        $table->index(['principal_type', 'principal_id']);
    }

    public function up(): void
    {
        Schema::create($this->t('purposes'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $table->string('key');
            $table->string('name');
            $table->string('basis');                       // consent | legitimate_use
            $table->string('legitimate_use')->nullable();
            $table->json('data_items');
            $table->text('description');
            $table->unsignedInteger('retention_days')->nullable();
            $table->boolean('child_blocked')->default(false);
            $table->string('child_exemption')->nullable();
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(array_filter([config('sahmati.tenancy.enabled') ? config('sahmati.tenancy.column', 'tenant_id') : null, 'key']));
        });

        Schema::create($this->t('notices'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $table->json('purpose_keys');
            $table->unsignedInteger('version');
            $table->string('locale', 10)->default('en');
            $table->longText('body');
            $table->json('data_items');
            $table->string('withdraw_url');
            $table->string('rights_url');
            $table->text('complaint_info');
            $table->text('contact');
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('consents'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $this->principal($table);
            $table->string('purpose_key')->index();
            $table->foreignUlid('notice_id');
            $table->string('action');                      // grant | deny | withdraw
            $table->string('actor')->default('self');      // self | guardian | nominee
            $table->string('actor_ref')->nullable();
            $table->string('source')->default('web');
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('at')->index();
            $table->timestamps();                          // append-only: never updated
        });

        Schema::create($this->t('principal_states'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $this->principal($table);
            $table->boolean('is_child')->default(false);
            $table->timestamp('restricted_at')->nullable();
            $table->timestamp('anonymised_at')->nullable();
            $table->timestamp('last_activity_at')->nullable();
            $table->timestamp('notified_inactivity_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('guardians'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $this->principal($table);
            $table->string('guardian_type');
            $table->string('guardian_id');
            $table->string('kind');                        // parent | disability_guardian
            $table->string('verification_method');
            $table->string('verification_ref')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('nominees'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $this->principal($table);
            $table->string('name');
            $table->string('contact');
            $table->timestamp('added_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('data_requests'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $this->principal($table);
            $table->string('type');
            $table->string('status')->default('open')->index();
            $table->string('actor')->default('self');
            $table->string('identity_method');
            $table->json('details')->nullable();
            $table->timestamp('due_at')->index();
            $table->string('rejected_reason')->nullable();
            $table->text('rejected_note')->nullable();
            $table->json('response')->nullable();
            $table->timestamp('overdue_notified_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('holds'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $this->principal($table);
            $table->string('kind');                        // legal | rule_8_3 | purpose
            $table->string('law_ref')->nullable();
            $table->json('scope')->nullable();
            $table->timestamp('until')->nullable()->index();
            $table->timestamps();
        });

        Schema::create($this->t('processing_logs'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $this->principal($table);
            $table->string('actor')->nullable();
            $table->string('action');
            $table->string('purpose_key')->nullable();
            $table->string('resource')->nullable();
            $table->json('fields')->nullable();
            $table->timestamp('at')->index();
            $table->timestamps();
        });

        Schema::create($this->t('sharing_logs'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $this->principal($table);
            $table->string('recipient_id');
            $table->string('recipient_kind');              // processor | fiduciary
            $table->json('data_items');
            $table->string('purpose_key')->nullable();
            $table->timestamp('at')->index();
            $table->timestamps();
        });

        Schema::create($this->t('breaches'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $table->timestamp('aware_at');
            $table->timestamp('occurred_at')->nullable();
            $table->string('kind');                        // confidentiality | integrity | availability
            $table->text('description');
            $table->string('location')->nullable();
            $table->text('likely_impact')->nullable();
            $table->json('data_items')->nullable();
            $table->unsignedInteger('affected_count')->nullable();
            $table->timestamp('initial_notice_at')->nullable();
            $table->timestamp('report_due_at')->index();
            $table->timestamp('extension_until')->nullable();
            $table->timestamp('reported_at')->nullable();
            $table->text('cause')->nullable();
            $table->text('mitigation')->nullable();
            $table->text('remediation')->nullable();
            $table->text('findings')->nullable();
            $table->string('status')->default('open');
            $table->timestamp('due_soon_notified_at')->nullable();
            $table->timestamp('overdue_notified_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('breach_notifications'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $table->foreignUlid('breach_id')->index();
            $this->principal($table);
            $table->string('channel');
            $table->json('content');
            $table->timestamp('sent_at');
            $table->timestamps();
        });

        Schema::create($this->t('notice_deliveries'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->tenant($table);
            $table->foreignUlid('notice_id')->index();
            $this->principal($table);
            $table->string('channel');
            $table->timestamp('sent_at');
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();
        });

        $this->upMarkers();
    }

    public function upMarkers(): void
    {
        // One-time job markers (e.g. "retention.due fired for consent X").
        Schema::create($this->t('markers'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('key')->unique();
            $table->timestamp('at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach ([
            'markers', 'notice_deliveries', 'breach_notifications', 'breaches', 'sharing_logs', 'processing_logs',
            'holds', 'data_requests', 'nominees', 'guardians', 'principal_states', 'consents', 'notices', 'purposes',
        ] as $name) {
            Schema::dropIfExists($this->t($name));
        }
    }
};
