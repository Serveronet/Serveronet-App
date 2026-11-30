<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('sites') && ! Schema::hasColumn('sites', 'is_private')) {
            Schema::table('sites', function (Blueprint $table) {
                $table->boolean('is_private')->default(false)->index();
            });
        }

        if (Schema::hasTable('sites') && ! Schema::hasColumn('sites', 'snsec_local_member_id')) {
            Schema::table('sites', function (Blueprint $table) {
                $table->string('snsec_local_member_id', 52)->nullable();
            });
        }

        if (Schema::hasTable('site_peers') && ! Schema::hasColumn('site_peers', 'member_visitor_id')) {
            Schema::table('site_peers', function (Blueprint $table) {
                $table->string('member_visitor_id', 52)->nullable();
                $table->timestamp('member_verified_at', 6)->nullable();
                $table->index(['site_id', 'member_verified_at']);
            });
        }

        if (Schema::hasTable('cached_resources') && ! Schema::hasColumn('cached_resources', 'site_id')) {
            Schema::table('cached_resources', function (Blueprint $table) {
                $table->string('site_id')->nullable()->index();
            });
        }

        /* Admission hot path: roster is evaluated from grant records on every
         * handshake and every tunnel request. */
        if (Schema::hasTable('visitor_records') && ! $this->hasIndex('visitor_records', 'visitor_records_grant_roster_index')) {
            Schema::table('visitor_records', function (Blueprint $table) {
                $table->index(['site_id', 'is_grant_record', 'grantee_visitor_id'], 'visitor_records_grant_roster_index');
            });
        }

        if (Schema::hasTable('content_retrievals') && ! $this->hasIndex('content_retrievals', 'content_retrievals_retrieval_id_index')) {
            Schema::table('content_retrievals', function (Blueprint $table) {
                $table->index('retrieval_id', 'content_retrievals_retrieval_id_index');
            });
        }
    }

    protected function hasIndex(string $table, string $index): bool
    {
        foreach (Schema::getIndexes($table) as $row) {
            if (($row['name'] ?? null) === $index) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {

    }
};
