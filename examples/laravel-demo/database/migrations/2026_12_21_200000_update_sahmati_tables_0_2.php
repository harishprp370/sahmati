<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Additive changes after sahmati/laravel 0.1.0 (spec/data-model.md):
// - one Rule 8(3) log hold per resource (holds.resource), replacing the growing scope array;
// - indexes for the consent check and the deadline job;
// - principal_states.inactivity_erased_at (H-5) and erasure generations (H-6): erase-once is per
//   erasure, so a later erasure request erases data that came back.
return new class extends Migration
{
    private function t(string $name): string
    {
        return config('sahmati.table_prefix', 'sahmati_').$name;
    }

    public function up(): void
    {
        Schema::table($this->t('holds'), function (Blueprint $table) {
            // The one resource a Rule 8(3) log hold keeps, and its SHA-256 for the unique key
            // (a hash keeps the index short enough for MySQL). Null for other holds.
            $table->text('resource')->nullable();
            $table->string('resource_hash', 64)->nullable();
            $table->unique(['principal_type', 'principal_id', 'resource_hash'], $this->t('holds').'_resource_unique');
        });

        // Split each existing Rule 8(3) hold into one row per resource it lists.
        DB::table($this->t('holds'))->where('kind', 'rule_8_3')->whereNull('resource_hash')->orderBy('id')
            ->chunkById(500, function ($holds) {
                foreach ($holds as $hold) {
                    $scope = json_decode((string) $hold->scope, true);
                    if (! is_array($scope) || $scope === []) {
                        continue;   // a whole-person hold stays as it is
                    }
                    foreach (array_values(array_unique(array_map('strval', $scope))) as $i => $resource) {
                        if ($i === 0) {
                            DB::table($this->t('holds'))->where('id', $hold->id)
                                ->update(['resource' => $resource, 'resource_hash' => hash('sha256', $resource), 'scope' => json_encode([$resource])]);

                            continue;
                        }
                        DB::table($this->t('holds'))->insertOrIgnore([
                            'id' => (string) Str::ulid(),
                            'principal_type' => $hold->principal_type,
                            'principal_id' => $hold->principal_id,
                            'kind' => 'rule_8_3',
                            'law_ref' => $hold->law_ref,
                            'scope' => json_encode([$resource]),
                            'resource' => $resource,
                            'resource_hash' => hash('sha256', $resource),
                            'until' => $hold->until,
                            'created_at' => $hold->created_at,
                            'updated_at' => $hold->updated_at,
                        ]);
                    }
                }
            });

        Schema::table($this->t('consents'), function (Blueprint $table) {
            $table->index(['principal_type', 'principal_id', 'purpose_key', 'at'], $this->t('consents').'_latest_index');
        });

        Schema::table($this->t('data_requests'), function (Blueprint $table) {
            $table->index(['status', 'due_at'], $this->t('data_requests').'_status_due_index');
        });

        Schema::table($this->t('principal_states'), function (Blueprint $table) {
            $table->dateTime('inactivity_erased_at')->nullable();
            $table->unsignedInteger('erasure_generation')->default(0);
        });
        Schema::table($this->t('erasures'), function (Blueprint $table) {
            $table->unsignedInteger('generation')->default(0);
        });
        // 0.1.0's unique key had no generation; its name depends on the version that created it.
        $old = collect(Schema::getIndexes($this->t('erasures')))
            ->first(fn (array $i) => $i['unique'] && ! $i['primary'] && $i['columns'] === ['principal_type', 'principal_id', 'resource_hash']);
        Schema::table($this->t('erasures'), function (Blueprint $table) use ($old) {
            if ($old !== null) {
                $table->dropUnique($old['name']);
            }
            $table->unique(['principal_type', 'principal_id', 'generation', 'resource_hash'], $this->t('erasures').'_generation');
        });
    }

    public function down(): void
    {
        Schema::table($this->t('erasures'), function (Blueprint $table) {
            $table->dropUnique($this->t('erasures').'_generation');
            $table->dropColumn('generation');
            $table->unique(['principal_type', 'principal_id', 'resource_hash'], $this->t('erasures').'_once');
        });
        Schema::table($this->t('principal_states'), function (Blueprint $table) {
            $table->dropColumn(['inactivity_erased_at', 'erasure_generation']);
        });
        Schema::table($this->t('data_requests'), function (Blueprint $table) {
            $table->dropIndex($this->t('data_requests').'_status_due_index');
        });
        Schema::table($this->t('consents'), function (Blueprint $table) {
            $table->dropIndex($this->t('consents').'_latest_index');
        });
        Schema::table($this->t('holds'), function (Blueprint $table) {
            $table->dropUnique($this->t('holds').'_resource_unique');
            $table->dropColumn(['resource', 'resource_hash']);
        });
    }
};
