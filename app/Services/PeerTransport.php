<?php

namespace App\Services;

use App\Http\H;
use App\Support\SNSEC\SnsecClient;

/* Outbound peer entry point — one decision, one place: private sites travel the SNSEC
 * tunnel, public sites the v1 endpoints. Returns the response as an object with the
 * same shape v1 handlers produce (success/data/message). */
class PeerTransport
{
    public static function post(string $peerAddress, ?string $siteId, string $tunnelEndpoint, array $formParams, int $timeout = 10): object
    {
        if (SnsecGuard::isPrivateSite($siteId)) {
            $decoded = SnsecClient::call($peerAddress, $siteId, $tunnelEndpoint, $formParams, $timeout);
        } else {
            $url = H::a($peerAddress).static::v1Path($tunnelEndpoint);
            $client = H::setupClient(H::isTorAddress($peerAddress));
            $options = [
                'timeout' => H::timeoutAdjust(H::isTorAddress($peerAddress), $timeout),
                'form_params' => $formParams,
                'prepare_ip' => true,
            ];
            H::prepareOptions($options, $url);
            $decoded = json_decode((string) $client->post($url, $options)->getBody(), true);
        }

        if (! is_array($decoded)) {
            throw new \RuntimeException('Unparsable peer response');
        }

        return json_decode(json_encode($decoded));
    }

    public static function v1Path(string $tunnelEndpoint): string
    {
        if (str_starts_with($tunnelEndpoint, 'receive_message_')) {
            return 'p2p_api/v1/'.str_replace('receive_message_', 'receive_message_endpoint_', $tunnelEndpoint);
        }

        return 'p2p_api/v1/'.$tunnelEndpoint;
    }
}
