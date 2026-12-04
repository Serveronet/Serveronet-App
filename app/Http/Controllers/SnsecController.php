<?php

namespace App\Http\Controllers;

use App\Http\Consts;
use App\Http\H;
use App\Models\Peer;
use App\Models\Site;
use App\Models\SitePeer;
use App\Models\SnsecSession;
use App\Services\AuditService;
use App\Services\MembershipService;
use App\Services\PQCryptoService;
use App\Services\SnsecIdentityResolver;
use App\Support\SNSEC\Aead;
use App\Support\SNSEC\KeySchedule;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use ParagonIE\PQCrypto\Compat;

//TODO Clean up
/* SNSEC handshake + resumption, responder side. Mutual identity presentation
 * (visitor_id + ML-DSA-65 verification key), X-Wing key establishment to a
 * fresh requester-ephemeral key, and the responder-side roster gate. */
class SnsecController extends Controller
{
    public function handleHandshake(Request $request): JsonResponse
    {
        $raw = $request->input('handshake_json');
        if (! is_string($raw) || strlen($raw) > Consts::snsecHandshakeMaxBytes) {
            return $this->refuse('snsec_error', null);
        }

        $msg = json_decode($raw);
        if (! is_object($msg) || ($msg->proto ?? '') !== Consts::snsecProto) {
            return $this->refuse('snsec_error', null);
        }

        $site_id = $msg->site_id ?? null;
        if (! $site_id || ! H::isValidHashedId($site_id)) {
            return $this->refuse('snsec_error', null);
        }

        if (! Aead::usable()) {
            /* Fail-closed: never silently downgrade */
            AuditService::log('snsec_no_aead', $site_id);
            return $this->refuse('snsec_error', $site_id);
        }

        $site = Site::whereSiteId($site_id)->first();
        if (! $site || ! $site->is_private || ! $site->is_to_be_hosted) {
            /* Uniform response: unknown site, public site and non-hosting are indistinguishable */
            AuditService::noteRejection(AuditService::EVENT_NOT_MEMBER, $site_id, null, $request->ip(), ['site_unknown_or_unhosted' => true]);
            return $this->refuse('not_member', $site_id);
        }

        $visitorId = $msg->visitor_id ?? null;
        $vkB64 = $msg->vk_b64 ?? null;
        if (! $visitorId || ! is_string($vkB64) || ! is_string($msg->sig_a_b64 ?? null)) {
            AuditService::noteRejection(AuditService::EVENT_NOT_MEMBER, $site_id, null, $request->ip(), ['incomplete_identity' => true]);
            return $this->refuse('snsec_error', $site_id);
        }

        $nonceA = base64_decode($msg->nonce_a_b64 ?? '', true);
        $ephPkA = base64_decode($msg->kem_pub_eph_b64 ?? '', true);
        if ($nonceA === false || strlen($nonceA) < 16 || strlen($nonceA) > 64) {
            return $this->refuse('snsec_error', $site_id);
        }
        if ($ephPkA === false || strlen($ephPkA) !== Consts::xwingEncapsulationKeyBytes) {
            return $this->refuse('snsec_error', $site_id);
        }

        $transcriptA = KeySchedule::transcript(Consts::snsecProto, $site_id, $visitorId,
            $msg->nonce_a_b64, $msg->kem_pub_eph_b64);

        $pq = new PQCryptoService;
        if (! $pq->isCryptoCorrectVerKey($vkB64, $transcriptA, $msg->sig_a_b64)) {
            AuditService::noteRejection(AuditService::EVENT_NOT_MEMBER, $site_id, $visitorId, $request->ip(), ['bad_sig_a' => true]);
            return $this->refuse('snsec_error', $site_id);
        }

        /* Identity binding: visitor_id must be the hash of the presented key */
        $vkBytes = base64_decode($vkB64, true);
        if ($vkBytes === false || H::verKeyToHashedId($vkBytes) !== $visitorId) {
            AuditService::noteRejection(AuditService::EVENT_NOT_MEMBER, $site_id, $visitorId, $request->ip(), ['bad_vk_binding' => true]);
            return $this->refuse('snsec_error', $site_id);
        }

        /* THE boundary: responder-side roster check */
        if (! MembershipService::isAdmitted($site_id, $visitorId)) {
            AuditService::noteRejection(AuditService::EVENT_NOT_MEMBER, $site_id, $visitorId, $request->ip());
            return $this->refuse('not_member', $site_id);
        }

        $responder = SnsecIdentityResolver::identityForSite($site);
        if (! $responder) {
            AuditService::log('snsec_no_responder_identity', $site_id);
            return $this->refuse('snsec_error', $site_id);
        }

        if ($this->overSessionCap($site_id)) {
            return $this->refuse('snsec_error', $site_id);
        }

        try {
            $encapsulated = $pq->kemEncapsulateTo($ephPkA);
        } catch (\Throwable $th) {
            return $this->refuse('snsec_error', $site_id);
        }

        $nonceB = random_bytes(24);
        $sessionId = bin2hex(random_bytes(16));
        $kemCtB64 = base64_encode($encapsulated['ciphertext']);
        $nonceBB64 = base64_encode($nonceB);

        $transcriptB = KeySchedule::transcript(Consts::snsecProto, $site_id, $visitorId, $responder['visitor_id'],
            $msg->nonce_a_b64, $nonceBB64, $kemCtB64, $sessionId);

        $seed = decrypt($responder['holder']->encrypted_seed);
        $sigB = base64_encode(Compat::mldsa65_sign($seed, $transcriptB)->bytes());

        $keys = KeySchedule::sessionKeys($encapsulated['shared_key'], $transcriptA."\n".$transcriptB, $site_id);
        $ticketKey = KeySchedule::ticketKey($encapsulated['shared_key'], $site_id, $visitorId);
        $ticketId = bin2hex(random_bytes(16));

        SnsecSession::create([
            'session_id' => $sessionId,
            'site_id' => $site_id,
            'peer_visitor_id' => $visitorId,
            'peer_verification_key_base64' => $vkB64,
            'k_c2s_enc' => encrypt($keys['c2s']),
            'k_s2c_enc' => encrypt($keys['s2c']),
            'seq_c2s' => 0,
            'seq_s2c' => 0,
            'ticket_id' => $ticketId,
            'ticket_key_enc' => encrypt($ticketKey),
            'ticket_issued_at' => now(),
            'expires_at' => now()->addSeconds(Consts::snsecSessionTtlSeconds),
            'is_resumed' => false,
        ]);

        $this->markMemberPeer($site_id, $visitorId, $msg->client_address ?? null, $request->ip());

        AuditService::log(AuditService::EVENT_HANDSHAKE_OK, $site_id, $visitorId, $request->ip(), true,
            ['session' => $sessionId]);

        return response()->json([
            'status' => 'ok',
            'proto' => Consts::snsecProto,
            'session_id' => $sessionId,
            'visitor_id' => $responder['visitor_id'],
            'vk_b64' => $responder['verification_key_base64'],
            'nonce_b_b64' => $nonceBB64,
            'kem_ct_b64' => $kemCtB64,
            'sig_b_b64' => $sigB,
            'ticket_id' => $ticketId,
            'ticket_ttl' => Consts::snsecTicketTtlSeconds,
            'expires_in' => Consts::snsecSessionTtlSeconds,
            'transcript_b' => $transcriptB,
        ]);
    }

    public function handleResume(Request $request): JsonResponse
    {
        $raw = $request->input('resume_json');
        if (! is_string($raw) || strlen($raw) > Consts::snsecHandshakeMaxBytes) {
            return $this->refuse('snsec_error', null);
        }
        $msg = json_decode($raw);
        if (! is_object($msg) || ($msg->proto ?? '') !== Consts::snsecProto) {
            return $this->refuse('snsec_error', null);
        }

        $site_id = $msg->site_id ?? null;
        $ticketId = $msg->ticket_id ?? null;
        $nonceAB64 = $msg->nonce_a_b64 ?? null;
        if (! $site_id || ! $ticketId || ! $nonceAB64) {
            return $this->refuse('snsec_error', $site_id);
        }

        $nonceA = base64_decode($nonceAB64, true);
        if ($nonceA === false || strlen($nonceA) < 16 || strlen($nonceA) > 64) {
            return $this->refuse('snsec_error', $site_id);
        }

        $old = SnsecSession::where('ticket_id', $ticketId)->where('site_id', $site_id)->first();
        if (! $old || empty($old->ticket_key_enc)) {
            AuditService::noteRejection(AuditService::EVENT_NOT_MEMBER, $site_id, null, $request->ip(), ['unknown_ticket' => true]);
            return $this->refuse('snsec_error', $site_id);
        }

        /* The ticket has its own (short) lifetime, counted from issuance */
        if (! $old->ticket_issued_at || $old->ticket_issued_at->lt(now()->subSeconds(Consts::snsecTicketTtlSeconds))) {
            return $this->refuse('snsec_error', $site_id);
        }

        $transcriptR = KeySchedule::transcript('snsec-r', $site_id, $old->peer_visitor_id, $ticketId, $nonceAB64);

        $pq = new PQCryptoService;
        if (! $pq->isCryptoCorrectVerKey($old->peer_verification_key_base64, $transcriptR, $msg->sig_a_b64 ?? '')) {
            AuditService::noteRejection(AuditService::EVENT_NOT_MEMBER, $site_id, $old->peer_visitor_id, $request->ip(), ['bad_resume_sig' => true]);
            return $this->refuse('snsec_error', $site_id);
        }

        if (! MembershipService::isAdmitted($site_id, $old->peer_visitor_id)) {
            AuditService::noteRejection(AuditService::EVENT_NOT_MEMBER, $site_id, $old->peer_visitor_id, $request->ip(), ['revoked' => true]);
            return $this->refuse('not_member', $site_id);
        }

        $responder = SnsecIdentityResolver::identityForSite(Site::whereSiteId($site_id)->first());
        if (! $responder) {
            return $this->refuse('snsec_error', $site_id);
        }

        $nonceB = random_bytes(24);
        $newSessionId = bin2hex(random_bytes(16));
        $nonceBB64 = base64_encode($nonceB);

        $ticketKey = decrypt($old->ticket_key_enc);
        $keys = KeySchedule::sessionKeys($ticketKey, $transcriptR, $site_id);

        $transcriptB = KeySchedule::transcript('snsec-r', $site_id, $old->peer_visitor_id, $responder['visitor_id'],
            $nonceAB64, $nonceBB64, $newSessionId);
        $seed = decrypt($responder['holder']->encrypted_seed);
        $sigB = base64_encode(Compat::mldsa65_sign($seed, $transcriptB)->bytes());

        $newTicketId = bin2hex(random_bytes(16));
        $newTicketKey = KeySchedule::derive($ticketKey, $site_id.'|'.$old->peer_visitor_id.'|resume', 'snsec-ticket-next-v1');

        $old->update([
            'session_id' => $newSessionId,
            'k_c2s_enc' => encrypt($keys['c2s']),
            'k_s2c_enc' => encrypt($keys['s2c']),
            'seq_c2s' => 0,
            'seq_s2c' => 0,
            'ticket_id' => $newTicketId,
            'ticket_key_enc' => encrypt($newTicketKey),
            'ticket_issued_at' => now(),
            'expires_at' => now()->addSeconds(Consts::snsecSessionTtlSeconds),
            'is_resumed' => true,
        ]);

        AuditService::log(AuditService::EVENT_RESUME_OK, $site_id, $old->peer_visitor_id, $request->ip(), true, ['session' => $newSessionId]);

        return response()->json([
            'status' => 'ok',
            'proto' => Consts::snsecProto,
            'session_id' => $newSessionId,
            'visitor_id' => $responder['visitor_id'],
            'vk_b64' => $responder['verification_key_base64'],
            'nonce_b_b64' => $nonceBB64,
            'sig_b_b64' => $sigB,
            'ticket_id' => $newTicketId,
            'ticket_ttl' => Consts::snsecTicketTtlSeconds,
            'expires_in' => Consts::snsecSessionTtlSeconds,
            'transcript_b' => $transcriptB,
        ]);
    }

    protected function overSessionCap(string $site_id): bool
    {
        SnsecSession::where('site_id', $site_id)->where('expires_at', '<', now())->delete();
        $live = SnsecSession::where('site_id', $site_id)->where('expires_at', '>=', now())->count();
        return $live >= Consts::snsecMaxSessionsPerSite;
    }

    /* Verified member linkage on successful handshake. */
    protected function markMemberPeer(string $site_id, string $visitorId, ?string $clientAddress, ?string $ip): void
    {
        $address = $clientAddress ? H::a($clientAddress) : null;
        if (! $address && $ip) {
            $peer = Peer::where('ip', $ip)->first();
            $address = $peer?->client_address;
        }
        if (! $address) {
            return;
        }
        SitePeer::noteMemberVerified($site_id, $address, $visitorId);
        // $sitePeer = SitePeer::where(['site_id' => $site_id, 'client_address' => $address])->first();
        // if (! $sitePeer) {
        //     $sitePeer = new SitePeer;
        //     $sitePeer->site_id = $site_id;
        //     $sitePeer->client_address = $address;
        //     $sitePeer->source = 'snsec';
        // }
        // $sitePeer->member_visitor_id = $visitorId;
        // $sitePeer->member_verified_at = now();
        // $sitePeer->last_successfully_verified_at = now();
        // $sitePeer->archived_at = null;
        // $sitePeer->save();
    }

    protected function refuse(string $reason, ?string $site_id): JsonResponse
    {
        return response()->json([
            'status' => 'refused',
            'reason' => $reason,
        ], 403);
    }
}
