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
        if (! Schema::hasTable('snsec_sessions')) {
            Schema::create('snsec_sessions', function (Blueprint $table) {
                $table->id();
                $table->string('session_id', 32)->unique();
                $table->string('site_id', 52)->index();
                $table->string('peer_visitor_id', 52);
                $table->text('peer_verification_key_base64')->nullable();
                $table->text('k_c2s_enc');
                $table->text('k_s2c_enc');
                $table->bigInteger('seq_c2s')->default(0);
                $table->bigInteger('seq_s2c')->default(0);
                $table->string('ticket_id', 32)->nullable()->unique();
                $table->text('ticket_key_enc')->nullable();
                $table->timestamp('ticket_issued_at', 6)->nullable();
                $table->timestamp('expires_at', 6)->nullable();
                $table->boolean('is_resumed')->default(false);
                $table->timestamps();

                $table->index(['peer_visitor_id', 'site_id']);
            });
        }

        if (! Schema::hasTable('snsec_peer_sessions')) {
            Schema::create('snsec_peer_sessions', function (Blueprint $table) {
                $table->id();
                $table->string('peer_address', 255);
                $table->string('site_id', 52);
                $table->string('session_id', 32)->nullable();
                $table->string('peer_visitor_id', 52)->nullable();
                $table->string('local_visitor_id', 52)->nullable();
                $table->text('peer_verification_key_base64')->nullable();
                $table->boolean('responder_roster_bound')->default(false);
                $table->text('k_send_enc')->nullable();
                $table->text('k_recv_enc')->nullable();
                $table->bigInteger('seq_send')->default(0);
                $table->bigInteger('seq_recv')->default(0);
                $table->string('ticket_id', 32)->nullable();
                $table->text('ticket_key_enc')->nullable();
                $table->timestamp('ticket_issued_at', 6)->nullable();
                $table->timestamp('expires_at', 6)->nullable();
                $table->timestamps();

                $table->unique(['peer_address', 'site_id']);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('snsec_peer_sessions');
        Schema::dropIfExists('snsec_sessions');
    }
};
