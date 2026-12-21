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

    private function principal(Blueprint $table, bool $unique = false): void
    {
        $table->string('principal_type');
        $table->string('principal_id');
        // Explicit names: the defaults can pass MySQL's 64-character limit.
        $unique
            ? $table->unique(['principal_type', 'principal_id'], $table->getTable().'_principal_unique')
            : $table->index(['principal_type', 'principal_id'], $table->getTable().'_principal_index');
    }

    public function up(): void
    {
        Schema::create($this->t('purposes'), function (Blueprint $table) {
            $table->ulid('id')->primary();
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
            $table->unique('key');
        });

        Schema::create($this->t('notices'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->json('purpose_keys');
            $table->unsignedInteger('version');
            $table->string('locale', 10)->default('en');
            $table->longText('body');
            $table->json('data_items');
            $table->string('withdraw_url');
            $table->string('rights_url');
            $table->text('complaint_info');
            $table->text('contact');
            $table->dateTime('published_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('consents'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->principal($table);
            $table->string('purpose_key')->index();
            $table->foreignUlid('notice_id');
            $table->string('action');                      // grant | deny | withdraw
            $table->string('actor')->default('self');      // self | guardian | nominee
            $table->string('actor_ref')->nullable();
            $table->string('source')->default('web');
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->dateTime('at')->index();
            $table->timestamps();                          // append-only: never updated
        });

        Schema::create($this->t('principal_states'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->principal($table, unique: true); // one state per person: a duplicate could hide a child flag
            $table->boolean('is_child')->default(false);
            $table->dateTime('restricted_at')->nullable();
            $table->dateTime('anonymised_at')->nullable();
            $table->dateTime('last_activity_at')->nullable();
            $table->dateTime('notified_inactivity_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('guardians'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->principal($table);
            $table->string('guardian_type');
            $table->string('guardian_id');
            $table->string('kind');                        // parent | disability_guardian
            $table->string('verification_method');
            $table->string('verification_ref')->nullable();
            $table->dateTime('verified_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('nominees'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->principal($table);
            $table->string('name');
            $table->string('contact');
            $table->dateTime('added_at');
            $table->dateTime('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('data_requests'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->principal($table);
            $table->string('type');
            $table->string('status')->default('open')->index();
            $table->string('actor')->default('self');
            $table->string('identity_method');
            $table->json('details')->nullable();
            $table->dateTime('due_at')->index();
            $table->string('rejected_reason')->nullable();
            $table->text('rejected_note')->nullable();
            $table->longText('response')->nullable();   // encrypted
            $table->longText('progress')->nullable();   // encrypted: per-source erasure progress (R-3)
            $table->dateTime('overdue_notified_at')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('holds'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->principal($table);
            $table->string('kind');                        // legal | rule_8_3 | purpose
            $table->string('law_ref')->nullable();
            $table->json('scope')->nullable();
            $table->dateTime('until')->nullable()->index();
            $table->timestamps();
        });

        Schema::create($this->t('processing_logs'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->principal($table);
            $table->string('actor')->nullable();
            $table->string('action');
            $table->string('purpose_key')->nullable();
            $table->string('resource')->nullable();
            $table->json('fields')->nullable();
            $table->dateTime('at')->index();
            $table->timestamps();
        });

        Schema::create($this->t('sharing_logs'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->principal($table);
            $table->string('recipient_id');
            $table->string('recipient_kind');              // processor | fiduciary
            $table->json('data_items');
            $table->string('purpose_key')->nullable();
            $table->dateTime('at')->index();
            $table->timestamps();
        });

        Schema::create($this->t('breaches'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->dateTime('aware_at');
            $table->dateTime('occurred_at')->nullable();
            $table->string('kind');                        // confidentiality | integrity | availability
            $table->text('description');
            $table->string('location')->nullable();
            $table->text('likely_impact')->nullable();
            $table->json('data_items')->nullable();
            $table->unsignedInteger('affected_count')->nullable();
            $table->dateTime('initial_notice_at')->nullable();
            $table->dateTime('report_due_at')->index();
            $table->dateTime('extension_until')->nullable();
            $table->dateTime('reported_at')->nullable();
            $table->text('cause')->nullable();
            $table->text('mitigation')->nullable();
            $table->text('remediation')->nullable();
            $table->text('findings')->nullable();
            $table->string('status')->default('open');
            $table->dateTime('due_soon_notified_at')->nullable();
            $table->dateTime('overdue_notified_at')->nullable();
            $table->timestamps();
        });

        Schema::create($this->t('breach_notifications'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('breach_id')->index();
            $this->principal($table);
            $table->string('channel');
            $table->json('content');
            $table->dateTime('sent_at');
            $table->timestamps();
        });

        Schema::create($this->t('notice_deliveries'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->foreignUlid('notice_id')->index();
            $this->principal($table);
            $table->string('channel');
            $table->dateTime('sent_at');
            $table->dateTime('acknowledged_at')->nullable();
            $table->unique(['notice_id', 'principal_type', 'principal_id'], 'sahmati_delivery_once');
            $table->timestamps();
        });

        $this->upMarkers();
        $this->upErasures();
        $this->upProcessorNotifications();
    }

    public function upProcessorNotifications(): void
    {
        // Proof that processors were told to stop or erase (s.6(6), s.8(7)(b)).
        Schema::create($this->t('processor_notifications'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('processor');
            $table->string('event');
            $this->principal($table);
            $table->longText('payload');                  // encrypted
            $table->string('channel');                    // webhook | class
            $table->string('status')->default('pending')->index();   // pending | delivered | failed
            $table->unsignedInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->dateTime('delivered_at')->nullable();
            $table->timestamps();
        });
    }

    public function upErasures(): void
    {
        // What has been erased, so each resource is erased once (H-6).
        Schema::create($this->t('erasures'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $this->principal($table);
            $table->string('source');
            $table->text('resource');
            $table->char('resource_hash', 64);          // sha256 of resource: unique key that fits MySQL's index limit
            $table->ulid('request_id')->nullable()->index();
            $table->dateTime('erased_at');
            $table->timestamps();
            $table->unique(['principal_type', 'principal_id', 'resource_hash'], $this->t('erasures').'_once');   // explicit: the default name is over MySQL's 64 characters
        });
    }

    public function upMarkers(): void
    {
        // One-time job markers (e.g. "retention.due fired for consent X").
        Schema::create($this->t('markers'), function (Blueprint $table) {
            $table->ulid('id')->primary();
            $table->string('key')->unique();
            $table->dateTime('at');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach ([
            'erasures', 'processor_notifications', 'markers', 'notice_deliveries', 'breach_notifications', 'breaches', 'sharing_logs', 'processing_logs',
            'holds', 'data_requests', 'nominees', 'guardians', 'principal_states', 'consents', 'notices', 'purposes',
        ] as $name) {
            Schema::dropIfExists($this->t($name));
        }
    }
};
