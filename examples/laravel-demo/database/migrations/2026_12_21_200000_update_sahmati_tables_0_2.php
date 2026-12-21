<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

// Additive changes after sahmati/laravel 0.1.0 (spec/data-model.md):
// - one Rule 8(3) log hold per resource (holds.resource), replacing the growing scope array;
// - indexes for the consent check and the deadline job.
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
    }

    public function down(): void
    {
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
