<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Peer;

/* Audit & rejection log + reputation marking on refusals. */
class AuditService
{
    /* Rows older than this are pruned by the housekeeping loop. */
    const RETENTION_DAYS = 30;
    const RETENTION_MAX_ROWS = 50000;

    const EVENT_V1_REFUSAL = 'v1_private_site_refusal';
    const EVENT_NOT_MEMBER = 'snsec_not_member';
    const EVENT_REPLAY = 'snsec_replay_detected';
    const EVENT_AEAD_FAILURE = 'snsec_aead_failure';
    const EVENT_HANDSHAKE_OK = 'snsec_handshake_ok';
    const EVENT_RESUME_OK = 'snsec_resume_ok';
    const EVENT_MEMBERSHIP_ENROLL = 'membership_enroll';
    const EVENT_MEMBERSHIP_REVOKE = 'membership_revoke';
    const EVENT_ADMIN_ACTION = 'admin_action';

    public static function log(string $event, ?string $site_id = null, ?string $visitor_id = null, ?string $client_address = null, bool $success = false, array $details = []): void
    {
        AuditLog::create([
            'site_id' => $site_id,
            'event' => $event,
            'visitor_id' => $visitor_id,
            'client_address' => $client_address,
            'success' => $success,
            'details_json' => json_encode($details) ?: null,
            'created_at' => now(),
        ]);
    }

    /* Rejections reduce requester reputation (peer-facing refusals are hostile signals). */
    public static function noteRejection(string $event, ?string $site_id = null, ?string $visitor_id = null, ?string $clientAddress = null, array $details = [], int $reputationHit = -5): void
    {
        static::log($event, $site_id, $visitor_id, $clientAddress, false, $details);
        if ($clientAddress && $reputationHit < 0) {
            static::hitReputation($clientAddress, $reputationHit);
        }
    }

    /* Accepts a normalized client_address URL (requester side) or a bare IP (responder
     * side where the peer's URL is not known) so reputation hits are not silently lost. */
    protected static function hitReputation(string $clientAddress, int $hit): void
    {
        $peer = Peer::where('client_address', $clientAddress)->first()
            ?? Peer::where('ip', $clientAddress)->first();

        if (! $peer) {
            return;
        }

        $peer->reputation = max(-100, ($peer->reputation ?? 0) + $hit);
        $peer->save();
    }

    /* Bounded growth: drop rows past age or count caps. Called from housekeeping. */
    public static function prune(): void
    {
        AuditLog::where('created_at', '<', now()->subDays(self::RETENTION_DAYS))->delete();

        $count = AuditLog::count();
        if ($count > self::RETENTION_MAX_ROWS) {
            $cutoffId = AuditLog::orderByDesc('id')->skip(self::RETENTION_MAX_ROWS)->take(1)->value('id');
            if ($cutoffId) {
                AuditLog::where('id', '<=', $cutoffId)->delete();
            }
        }
    }
}
