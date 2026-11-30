<?php

namespace App\Http\Middleware;

use App\Http\Consts;
use App\Models\SnsecSession;
use App\Services\AuditService;
use App\Services\MembershipService;
use App\Support\SNSEC\Aead;
use App\Support\SNSEC\SnsecWire;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/* Inbound gate for p2p_api/v2/snsec_tunnel: authenticates the session, checks the roster,
 * decrypts the tunnel packet into the request and encrypts the response back. */
class SnsecAdmitted
{
    public function handle(Request $request, Closure $next)
    {
        $packetRaw = $request->input('snsec_packet');
        if (! is_string($packetRaw) || strlen($packetRaw) > Consts::snsecTunnelMaxBytes) {
            return $this->deny('bad_packet', null);
        }

        $packet = SnsecWire::decodePacket($packetRaw);
        if (! $packet) {
            return $this->deny('undecodable', null);
        }

        $session = SnsecSession::where('session_id', $packet['sid'])->first();
        if (! $session || ! $session->isLive()) {
            return $this->deny('session_expired', $packet['sid']);
        }

        if ($packet['seq'] <= $session->seq_c2s) {
            AuditService::noteRejection(AuditService::EVENT_REPLAY, $session->site_id, $session->peer_visitor_id,
                $request->ip(), ['seq' => $packet['seq'], 'last' => $session->seq_c2s]);
            return $this->deny('replay', $packet['sid']);
        }

        $aad = SnsecWire::aad($packet['sid'], $packet['seq'], 'c2s', $session->site_id);
        $plain = Aead::open($session->keyC2s(), $packet['ct'], $aad);
        if ($plain === null) {
            AuditService::noteRejection(AuditService::EVENT_AEAD_FAILURE, $session->site_id, $session->peer_visitor_id, $request->ip());
            return $this->deny('aead_failure', $packet['sid']);
        }

        $inner = json_decode(SnsecWire::unpad($plain), true);
        if (! is_array($inner) || empty($inner['endpoint']) || empty($inner['ts'])) {
            return $this->deny('malformed_inner', $packet['sid']);
        }

        if (abs(time() - (int) $inner['ts']) > Consts::snsecTimestampWindowSeconds) {
            AuditService::noteRejection(AuditService::EVENT_REPLAY, $session->site_id, $session->peer_visitor_id, $request->ip(), ['ts' => $inner['ts']]);
            return $this->deny('ts_window', $packet['sid']);
        }

        $endpoint = (string) $inner['endpoint'];
        if (! in_array($endpoint, Consts::snsecTunnelEndpoints, true)) {
            return $this->deny('endpoint_not_allowed', $packet['sid']);
        }

        if (! empty($inner['site_id']) && $inner['site_id'] !== $session->site_id) {
            AuditService::noteRejection('snsec_payload_site_mismatch', $session->site_id, $session->peer_visitor_id,
                $request->ip(), ['endpoint' => $endpoint, 'where' => 'envelope']);
            return $this->deny('site_mismatch', $packet['sid']);
        }

        /* Revocation takes effect on the next request inside a live session:
         * roster re-check per request against the current grant records. */
        if (! MembershipService::isAdmitted($session->site_id, $session->peer_visitor_id)) {
            AuditService::noteRejection(AuditService::EVENT_NOT_MEMBER, $session->site_id, $session->peer_visitor_id, $request->ip(),
                ['endpoint' => $endpoint]);
            $session->delete();
            return $this->deny('not_member', $packet['sid']);
        }

        $payload = is_array($inner['payload'] ?? null) ? $inner['payload'] : [];

        /* The session's site is authoritative — handlers must never
         * act on a peer-supplied site_id from the payload */
        if (array_key_exists('site_id', $payload) && $payload['site_id'] !== $session->site_id) {
            AuditService::noteRejection('snsec_payload_site_mismatch', $session->site_id, $session->peer_visitor_id,
                $request->ip(), ['endpoint' => $endpoint, 'where' => 'payload']);
            return $this->deny('payload_site_mismatch', $packet['sid']);
        }
        $payload['site_id'] = $session->site_id;
        $request->merge($payload);

        $request->attributes->set('snsec_endpoint', $endpoint);
        $request->attributes->set('snsec_site_id', $session->site_id);
        $request->attributes->set('snsec_visitor_id', $session->peer_visitor_id);
        $request->attributes->set('snsec_admitted', true);

        $session->seq_c2s = $packet['seq'];

        return $this->encryptResponse($session, $response = $next($request));
    }

    protected function encryptResponse(SnsecSession $session, $response)
    {
        $status = method_exists($response, 'getStatusCode') ? $response->getStatusCode() : 200;

        if ($response instanceof \Symfony\Component\HttpFoundation\StreamedResponse) {
            ob_start();
            $response->sendContent();
            $content = ob_get_clean();
        } else {
            $content = method_exists($response, 'getContent') ? $response->getContent() : json_encode($response);
        }

        /* Tunnel answers are single AEAD blobs; oversized bodies are refused, not streamed */
        if (strlen((string) $content) > Consts::snsecTunnelMaxBytes) {
            return $this->deny('response_too_large', $session->session_id);
        }

        $session->seq_s2c++;
        $session->save();

        $plain = SnsecWire::pad((string) $content);
        $aad = SnsecWire::aad($session->session_id, $session->seq_s2c, 's2c', $session->site_id);
        $sealed = Aead::seal($session->keyS2c(), $plain, $aad);

        return new JsonResponse([
            'snsec_packet' => SnsecWire::encodePacket($session->session_id, $session->seq_s2c, $sealed),
        ], $status);
    }

    /* Fail closed; responses to private-site traffic never leak plaintext.
     * The classification rides both 'reason' and 'snsec_error' so the client's
     * retry vocabulary matches. */
    protected function deny(string $reason, ?string $sid): JsonResponse
    {
        return new JsonResponse([
            'status' => 'error',
            'reason' => $reason,
            'snsec_error' => $reason,
        ], 403);
    }
}
