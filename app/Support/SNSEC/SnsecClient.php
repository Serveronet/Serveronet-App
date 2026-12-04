<?php

namespace App\Support\SNSEC;

use App\Http\Consts;
use App\Http\H;
use App\Models\Site;
use App\Models\SitePeer;
use App\Models\SnsecPeerSession;
use App\Services\AuditService;
use App\Services\PQCryptoService;
use App\Services\RosterStore;
use App\Services\SnsecIdentityResolver;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;
use ParagonIE\PQCrypto\Compat;

/* Outbound SNSEC channel: handshake/resume state machine + encrypted request-response. */
class SnsecClient
{
    /* Endpoints an unbound (bootstrap) session may use: only membership-repair reads. */
    const BOOTSTRAP_ENDPOINTS = ['request_modified_between_dates', 'request_data_endpoint', 'echo'];

    public static function call(string $peerAddress, string $siteId, string $endpoint, array $payload, int $timeout = 10): array
    {
        $peerAddress = H::a($peerAddress);

        $session = static::liveSession($peerAddress, $siteId, $timeout);

        /* Bootstrap sessions (responder not verified against our roster) may only pull
         * replication feeds and site definitions, never exchange site content. */
        if (! $session->responder_roster_bound && ! in_array($endpoint, static::BOOTSTRAP_ENDPOINTS, true)) {
            throw new SnsecException('Bootstrap session limited until responder is rostered', 'roster_unbound');
        }

        try {
            return static::sendPacket($session, $endpoint, $payload, $timeout);
        } catch (SnsecException $e) {
            if (in_array($e->reason, ['session_expired', 'aead_failure', 'replay', 'bad_packet', 'undecodable', 'malformed_inner'], true)) {
                SnsecPeerSession::where('peer_address', $peerAddress)->where('site_id', $siteId)->delete();
                $session = static::openSession($peerAddress, $siteId, $timeout);
                return static::sendPacket($session, $endpoint, $payload, $timeout);
            }
            throw $e;
        }
    }

    public static function liveSession(string $peerAddress, string $siteId, int $timeout): SnsecPeerSession
    {
        $row = SnsecPeerSession::where('peer_address', $peerAddress)->where('site_id', $siteId)->first();
        if ($row && $row->isLive() && $row->session_id) {
            return $row;
        }
        return static::openSession($peerAddress, $siteId, $timeout);
    }

    protected static function openSession(string $peerAddress, string $siteId, int $timeout): SnsecPeerSession
    {
        $row = SnsecPeerSession::where('peer_address', $peerAddress)->where('site_id', $siteId)->first();

        if ($row && $row->ticket_id && $row->ticketKey() && $row->ticketLive()) {
            try {
                return static::resume($row, $timeout);
            } catch (SnsecException $e) {
                if (in_array($e->reason, ['not_member'], true)) {
                    throw $e;
                }
                info('SNSEC resume failed, full handshake: '.$e->getMessage());
            }
        }

        return static::handshake($peerAddress, $siteId, $timeout);
    }

    /* Full PQ handshake */
    protected static function handshake(string $peerAddress, string $siteId, int $timeout): SnsecPeerSession
    {
        if (! Aead::usable()) {
            throw new SnsecException('No AEAD available — refusing plaintext for private site', 'no_aead');
        }

        $site = Site::whereSiteId($siteId)->first();
        if (! $site) {
            throw new SnsecException('Site unknown locally', 'site_unknown');
        }

        $identity = SnsecIdentityResolver::identityForSite($site);
        if (! $identity) {
            throw new SnsecException('No local member identity for site '.$siteId, 'no_local_member_identity');
        }

        [$ephDk, $ephEk] = Compat::xwing_keygen();
        $nonceA = random_bytes(24);
        $nonceAB64 = base64_encode($nonceA);
        $ephPubB64 = base64_encode($ephEk->bytes());

        $transcriptA = KeySchedule::transcript(Consts::snsecProto, $siteId, $identity['visitor_id'], $nonceAB64, $ephPubB64);

        $pq = new PQCryptoService;
        $sigA = $pq->generateSignature($identity['holder'], $transcriptA);

        $handshake = [
            'proto' => Consts::snsecProto,
            'site_id' => $siteId,
            'visitor_id' => $identity['visitor_id'],
            'vk_b64' => $identity['verification_key_base64'],
            'nonce_a_b64' => $nonceAB64,
            'kem_pub_eph_b64' => $ephPubB64,
            'client_address' => H::getPublicSelfAddress(),
            'sig_a_b64' => $sigA,
        ];

        $body = static::httpPost($peerAddress, 'p2p_api/v2/snsec_handshake', ['handshake_json' => json_encode($handshake)], $timeout);

        if (($body['status'] ?? '') !== 'ok') {
            $reason = $body['reason'] ?? 'snsec_error';
            AuditService::noteRejection($reason === 'not_member' ? AuditService::EVENT_NOT_MEMBER : 'snsec_handshake_refused',
                $siteId, $identity['visitor_id'], $peerAddress, ['reason' => $reason]);
            throw new SnsecException('Handshake refused: '.$reason, $reason);
        }

        $responderId = $body['visitor_id'] ?? null;
        $responderVk = $body['vk_b64'] ?? null;
        if (! $responderId || ! is_string($responderVk)
            || H::verKeyToHashedId(base64_decode($responderVk, true) ?: '') !== $responderId) {
            throw new SnsecException('Responder identity binding invalid', 'snsec_error');
        }

        /* The responder must be a member once the roster is evaluable locally (fail closed).
         * While the site state is still unknown (no definition, no grants) the session is
         * permitted but stays UNBOUND and call() restricts it to membership-repair reads. */
        $rosterBound = static::responderBindsToRoster($siteId, $responderId);
        if (! $rosterBound && RosterStore::rosterEvaluable($siteId)) {
            AuditService::noteRejection('snsec_responder_not_rostered', $siteId, $responderId, $peerAddress);
            throw new SnsecException('Responder is not a member of the site roster', 'roster_unbound');
        }

        $transcriptB = KeySchedule::transcript(Consts::snsecProto, $siteId, $identity['visitor_id'], $responderId,
            $nonceAB64, (string) ($body['nonce_b_b64'] ?? ''), (string) ($body['kem_ct_b64'] ?? ''), (string) ($body['session_id'] ?? ''));

        /* Never trust a server-echoed transcript string: re-derive and cross-check */
        if (! $pq->isCryptoCorrectVerKey($responderVk, $transcriptB, $body['sig_b_b64'] ?? '')
            || ($body['transcript_b'] ?? null) !== $transcriptB) {
            throw new SnsecException('Responder transcript signature invalid', 'snsec_error');
        }

        $kemCt = base64_decode($body['kem_ct_b64'] ?? '', true);
        if ($kemCt === false) {
            throw new SnsecException('Bad KEM ciphertext', 'snsec_error');
        }

        $sharedSecret = $pq->kemDecapsulate($ephDk->bytes(), $kemCt);
        $keys = KeySchedule::sessionKeys($sharedSecret, $transcriptA."\n".$transcriptB, $siteId);

        $row = SnsecPeerSession::firstOrNew(['peer_address' => $peerAddress, 'site_id' => $siteId]);
        $row->fill([
            'session_id' => $body['session_id'],
            'peer_visitor_id' => $responderId,
            'local_visitor_id' => $identity['visitor_id'],
            'peer_verification_key_base64' => $responderVk,
            'responder_roster_bound' => $rosterBound,
            'k_send_enc' => encrypt($keys['c2s']),
            'k_recv_enc' => encrypt($keys['s2c']),
            'seq_send' => 0,
            'seq_recv' => 0,
            'ticket_id' => $body['ticket_id'] ?? null,
            'ticket_key_enc' => isset($body['ticket_id']) ? encrypt(KeySchedule::ticketKey($sharedSecret, $siteId, $identity['visitor_id'])) : null,
            'ticket_issued_at' => now(),
            'expires_at' => now()->addSeconds((int) ($body['expires_in'] ?? Consts::snsecSessionTtlSeconds)),
        ]);
        $row->save();

        /* Requester-side marking (concept Q9): a roster-bound responder is a verified member
         * peer at the address WE dialed — seed of the member-preferred mix. Unbound bootstrap
         * responders are deliberately not marked. */
        if ($rosterBound) {
            SitePeer::noteMemberVerified($siteId, $peerAddress, $responderId);
        }

        return $row;
    }

    /* Ticket resumption — no PQ operations */
    protected static function resume(SnsecPeerSession $row, int $timeout): SnsecPeerSession
    {
        $siteId = $row->site_id;
        $nonceA = random_bytes(24);
        $nonceAB64 = base64_encode($nonceA);
        $ticketKey = $row->ticketKey();

        $transcriptR = KeySchedule::transcript('snsec-r', $siteId, $row->local_visitor_id, $row->ticket_id, $nonceAB64);

        $pq = new PQCryptoService;

        $identity = null;
        $site = Site::whereSiteId($siteId)->first();
        if ($site) {
            $localId = $row->local_visitor_id;
            $identity = SnsecIdentityResolver::identityForSite($site);
            if (! $identity || $identity['visitor_id'] !== $localId) {
                throw new SnsecException('Local identity changed; need full handshake', 'identity_mismatch');
            }
        }

        $sigA = $pq->generateSignature($identity['holder'], $transcriptR);

        $body = static::httpPost(H::a($row->peer_address), 'p2p_api/v2/snsec_resume', [
            'resume_json' => json_encode([
                'proto' => Consts::snsecProto,
                'site_id' => $siteId,
                'ticket_id' => $row->ticket_id,
                'nonce_a_b64' => $nonceAB64,
                'sig_a_b64' => $sigA,
            ]),
        ], $timeout);

        if (($body['status'] ?? '') !== 'ok') {
            throw new SnsecException('Resume refused: '.($body['reason'] ?? '?'), $body['reason'] ?? 'snsec_error');
        }

        $responderId = (string) ($body['visitor_id'] ?? '');
        $transcriptB = KeySchedule::transcript('snsec-r', $siteId, $row->local_visitor_id, $responderId,
            $nonceAB64, (string) ($body['nonce_b_b64'] ?? ''), (string) ($body['session_id'] ?? ''));

        if (! $pq->isCryptoCorrectVerKey($row->peer_verification_key_base64, $transcriptB, $body['sig_b_b64'] ?? '')
            || ($body['transcript_b'] ?? null) !== $transcriptB) {
            throw new SnsecException('Resumed responder signature invalid', 'snsec_error');
        }

        $keys = KeySchedule::sessionKeys($ticketKey, $transcriptR, $siteId);

        /* Binding recomputed every resume — never sticky */
        $rosterBound = static::responderBindsToRoster($siteId, $row->peer_visitor_id);

        $row->fill([
            'responder_roster_bound' => $rosterBound,
            'session_id' => $body['session_id'],
            'k_send_enc' => encrypt($keys['c2s']),
            'k_recv_enc' => encrypt($keys['s2c']),
            'seq_send' => 0,
            'seq_recv' => 0,
            'ticket_id' => $body['ticket_id'] ?? null,
            'ticket_key_enc' => isset($body['ticket_id'])
                ? encrypt(KeySchedule::derive($ticketKey, $siteId.'|'.$row->local_visitor_id.'|resume', 'snsec-ticket-next-v1'))
                : null,
            'ticket_issued_at' => now(),
            'expires_at' => now()->addSeconds((int) ($body['expires_in'] ?? Consts::snsecSessionTtlSeconds)),
        ]);
        $row->save();

        /* Resume proves the responder is still live at this address; refresh the verified
         * recency when its membership holds (keeps the member-preferred mix warm). */
        if ($rosterBound) {
            SitePeer::noteMemberVerified($siteId, $row->peer_address, (string) $row->peer_visitor_id);
        }

        return $row;
    }

    /* Responder identity must be a member of the site per our local roster view. */
    public static function responderBindsToRoster(string $siteId, ?string $responderVisitorId): bool
    {
        if (! $responderVisitorId) {
            return false;
        }

        return RosterStore::isMember($siteId, $responderVisitorId);
    }

    protected static function sendPacket(SnsecPeerSession $row, string $endpoint, array $payload, int $timeout): array
    {
        $seq = $row->seq_send + 1;
        $inner = SnsecWire::pad(json_encode([
            'endpoint' => $endpoint,
            'site_id' => $row->site_id,
            'ts' => time(),
            'payload' => $payload,
        ]));

        $aad = SnsecWire::aad($row->session_id, $seq, 'c2s', $row->site_id);
        $sealed = Aead::seal($row->keySend(), $inner, $aad);
        $packet = SnsecWire::encodePacket($row->session_id, $seq, $sealed);

        $body = static::httpPost(H::a($row->peer_address), 'p2p_api/v2/snsec_tunnel', ['snsec_packet' => $packet], $timeout);

        return static::decodeTunnelResponse($row, $body, $seq);
    }

    /* A genuine tunnel response is ALWAYS an snsec_packet bound to
     * this session (sid+seq+K_s2c). Plaintext bodies are forgeries or downgrades. */
    public static function decodeTunnelResponse(SnsecPeerSession $row, array $body, int $sentSeq): array
    {
        if (empty($body['snsec_packet'])) {
            throw new SnsecException('Plaintext tunnel response rejected', 'snsec_error');
        }

        $decodedPacket = SnsecWire::decodePacket($body['snsec_packet']);
        if (! $decodedPacket || $decodedPacket['sid'] !== $row->session_id) {
            throw new SnsecException('Response packet identity mismatch', 'snsec_error');
        }
        if ($decodedPacket['seq'] <= $row->seq_recv) {
            throw new SnsecException('Response replay', 'replay');
        }
        $aadS2c = SnsecWire::aad($row->session_id, $decodedPacket['seq'], 's2c', $row->site_id);
        $plain = Aead::open($row->keyRecv(), $decodedPacket['ct'], $aadS2c);
        if ($plain === null) {
            throw new SnsecException('Response AEAD failure', 'aead_failure');
        }
        $decoded = json_decode(SnsecWire::unpad($plain), true);
        if (! is_array($decoded)) {
            throw new SnsecException('Response not JSON', 'snsec_error');
        }

        $row->seq_send = $sentSeq;
        $row->seq_recv = $decodedPacket['seq'];
        $row->save();

        return $decoded;
    }

    /* Tunnel responses arrive decrypted here; refusals arrive as classified snsec_error reasons. */
    protected static function httpPost(string $peerAddress, string $path, array $form, int $timeout): array
    {
        $url = H::a($peerAddress).$path;
        $client = H::setupClient(H::isTorAddress($peerAddress));
        $options = [
            'timeout' => H::timeoutAdjust(H::isTorAddress($peerAddress), $timeout),
            'form_params' => $form,
            'prepare_ip' => true,
        ];
        H::prepareOptions($options, $url);

        try {
            $response = $client->post($url, $options);
        } catch (ClientException $e) {
            $status = $e->getResponse()->getStatusCode();
            $content = (string) $e->getResponse()->getBody();
            $decoded = json_decode($content, true);
            if (is_array($decoded)) {
                $reason = $decoded['snsec_error'] ?? ($decoded['reason'] ?? 'snsec_error');
                throw new SnsecException('Peer refused: '.$content, is_string($reason) ? $reason : 'snsec_error');
            }
            throw new SnsecException('HTTP error '.$status, 'http_error');
        } catch (GuzzleException $e) {
            throw new SnsecException('Peer unreachable: '.$e->getMessage(), 'unreachable');
        }

        $decoded = json_decode((string) $response->getBody(), true);
        if (! is_array($decoded)) {
            throw new SnsecException('Non-JSON response', 'snsec_error');
        }
        return $decoded;
    }
}
