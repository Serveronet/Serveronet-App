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
        if (Schema::hasTable('audit_log')) {
            return;
        }

        Schema::create('audit_log', function (Blueprint $table) {
            $table->increments('id');
            $table->string('site_id')->nullable()->index();
            $table->string('event')->index();
            $table->string('visitor_id', 52)->nullable();
            $table->string('client_address')->nullable();
            $table->boolean('success')->default(false);
            $table->text('details_json')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {

    }
};
