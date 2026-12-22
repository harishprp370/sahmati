<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Sahmati\Laravel\Notices\NoticeManager;

// Additive changes from the Node review's section 2 (spec/data-model.md), equal to the Node
// package's schema steps 7 to 9:
// - notices.scope_hash, unique with version: two publishes at once can't take the same version.
// - consents.seq, unique per person and purpose: records are ordered by it rather than by the
//   server clock, and two withdrawals at once can't both be saved. Older rows keep null.
// - data_requests.handled_by: who last started, completed or rejected a request.
return new class extends Migration
{
    private function t(string $name): string
    {
        return config('sahmati.table_prefix', 'sahmati_').$name;
    }

    public function up(): void
    {
        if (! Schema::hasColumn($this->t('notices'), 'scope_hash')) {
            Schema::table($this->t('notices'), function (Blueprint $table) {
                $table->string('scope_hash', 64)->nullable();
            });
        }
        DB::table($this->t('notices'))->whereNull('scope_hash')->orderBy('id')->chunkById(500, function ($notices) {
            foreach ($notices as $n) {
                DB::table($this->t('notices'))->where('id', $n->id)
                    ->update(['scope_hash' => NoticeManager::scopeHash($n->locale, (array) json_decode((string) $n->purpose_keys, true))]);
            }
        });
        Schema::table($this->t('notices'), function (Blueprint $table) {
            $table->unique(['scope_hash', 'version'], $this->t('notices').'_scope_version_unique');
        });

        Schema::table($this->t('consents'), function (Blueprint $table) {
            $table->unsignedInteger('seq')->nullable();
            $table->unique(['principal_type', 'principal_id', 'purpose_key', 'seq'], $this->t('consents').'_seq_unique');
        });

        Schema::table($this->t('data_requests'), function (Blueprint $table) {
            $table->string('handled_by', 191)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table($this->t('data_requests'), function (Blueprint $table) {
            $table->dropColumn('handled_by');
        });
        Schema::table($this->t('consents'), function (Blueprint $table) {
            $table->dropUnique($this->t('consents').'_seq_unique');
            $table->dropColumn('seq');
        });
        Schema::table($this->t('notices'), function (Blueprint $table) {
            $table->dropUnique($this->t('notices').'_scope_version_unique');
            $table->dropColumn('scope_hash');
        });
    }
};
