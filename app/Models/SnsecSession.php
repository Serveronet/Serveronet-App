<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/* Responder-side SNSEC session */
class SnsecSession extends Model
{
    protected $table = 'snsec_sessions';

    protected $casts = [
        'expires_at' => 'datetime',
        'ticket_issued_at' => 'datetime',
    ];

    protected $hidden = [
        'k_c2s_enc',
        'k_s2c_enc',
        'ticket_key_enc',
    ];

    public $fillable = [
        'session_id',
        'site_id',
        'peer_visitor_id',
        'peer_verification_key_base64',
        'k_c2s_enc',
        'k_s2c_enc',
        'seq_c2s',
        'seq_s2c',
        'ticket_id',
        'ticket_key_enc',
        'ticket_issued_at',
        'expires_at',
        'is_resumed',
    ];

    public function keyC2s(): ?string
    {
        return $this->k_c2s_enc ? decrypt($this->k_c2s_enc) : null;
    }

    public function keyS2c(): ?string
    {
        return $this->k_s2c_enc ? decrypt($this->k_s2c_enc) : null;
    }

    public function isLive(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isFuture();
    }
}
