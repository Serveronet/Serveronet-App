<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/* Requester-side SNSEC session state per peer */
class SnsecPeerSession extends Model
{
    protected $table = 'snsec_peer_sessions';

    protected $casts = [
        'expires_at' => 'datetime',
        'ticket_issued_at' => 'datetime',
    ];

    protected $hidden = [
        'k_send_enc',
        'k_recv_enc',
        'ticket_key_enc',
    ];

    public $fillable = [
        'peer_address',
        'site_id',
        'session_id',
        'peer_visitor_id',
        'local_visitor_id',
        'peer_verification_key_base64',
        'responder_roster_bound',
        'k_send_enc',
        'k_recv_enc',
        'seq_send',
        'seq_recv',
        'ticket_id',
        'ticket_key_enc',
        'ticket_issued_at',
        'expires_at',
    ];

    public function keySend(): ?string
    {
        return $this->k_send_enc ? decrypt($this->k_send_enc) : null;
    }

    public function keyRecv(): ?string
    {
        return $this->k_recv_enc ? decrypt($this->k_recv_enc) : null;
    }

    public function ticketKey(): ?string
    {
        return $this->ticket_key_enc ? decrypt($this->ticket_key_enc) : null;
    }

    public function isLive(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isFuture();
    }

    /* Resumption tickets have their own short lifetime, independent of the session. */
    public function ticketLive(): bool
    {
        return $this->ticket_id && $this->ticket_issued_at !== null
            && $this->ticket_issued_at->gt(now()->subSeconds(\App\Http\Consts::snsecTicketTtlSeconds));
    }
}
