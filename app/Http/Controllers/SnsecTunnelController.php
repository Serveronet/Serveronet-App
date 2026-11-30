<?php

namespace App\Http\Controllers;

use App\Dicts\SysProps;
use Illuminate\Http\Request;

/* Dispatches authenticated tunnel requests to the existing site-scoped handlers.
 * The SNSEC session itself carries the confidentiality; payloads flow unchanged. */
class SnsecTunnelController extends Controller
{
    public function handle(Request $request)
    {
        $endpoint = $request->attributes->get('snsec_endpoint');

        switch (true) {
            case $endpoint === 'echo':
                return $this->return_success($request->input('payload_echo', null));

            case str_starts_with($endpoint, 'receive_message_'):
                return $this->forwardProcessNewMessage($request);

            case $endpoint === 'request_data_endpoint':
                return (new ClientController)->handlePeerRequestingData($request);

            case $endpoint === 'request_modified_between_dates':
                return (new ClientController)->handleRequestModifiedBetweenDates($request);

            case $endpoint === 'p2p_query_endpoint':
                return (new QueryController)->p2pQueryEndpoint($request);

            case $endpoint === 'p2p_visitor_files':
                return (new BackendController)->getSiteVisitorFilesP2pApi($request);

            case $endpoint === 'resource_upload_endpoint':
                if (! $this->justificationMatchesSession($request)) {
                    return $this->return_failure('site_mismatch');
                }
                return (new ClientController)->handleReceivedResourceUpload($request);

            case $endpoint === 'check_hashes_hosting_state':
                if (! $this->justificationMatchesSession($request)) {
                    return $this->return_failure('site_mismatch');
                }
                return (new ClientController)->handleHashesHostingStateCheck($request);

            case $endpoint === 'receive_fulfilled_retrieval':
                return (new ClientController)->handleReceiveFulfilledRetrieval($request);

            case $endpoint === 'receive_fulfilled_crowd_query':
                return (new ClientController)->handleReceiveFulfilledCrowdQuery($request);

            case $endpoint === 'check_site_hosting_state':
                return (new ClientController)->handleSiteHostingStateCheck($request);

            case $endpoint === 'check_site_hosting_eagerness':
                return (new ClientController)->handleSiteHostingEagernessCheck($request);

            default:
                return $this->return_failure('endpoint_not_allowed');
        }
    }

    protected function forwardProcessNewMessage(Request $request)
    {
        $messageJson = $request->input('message_json');
        if (! is_string($messageJson)) {
            return $this->return_failure('message_json required');
        }
        $decoded = json_decode($messageJson);
        if (! is_object($decoded)) {
            return $this->return_failure('malformed message');
        }

        /* Gossip served through this session must belong to the session's site —
         * wrapper site, and for record payloads also the site declared inside */
        $sessionSite = $request->attributes->get('snsec_site_id');
        $innerSite = \App\Services\SnsecGuard::innerSiteId($decoded->json_payload ?? null);
        $declared = $decoded->site_id ?? $innerSite;

        if (! is_string($declared) || $declared === '' || $declared !== $sessionSite
            || ($innerSite !== null && $innerSite !== $sessionSite)) {
            \App\Services\AuditService::noteRejection('snsec_payload_site_mismatch', $sessionSite,
                $request->attributes->get('snsec_visitor_id'), $request->ip(), ['endpoint' => 'receive_message']);

            return $this->return_failure('site_mismatch');
        }

        return (new ClientController)->processNewMessage($request);
    }

    /* The justification (a site definition record) must belong to the session's site. */
    protected function justificationMatchesSession(Request $request): bool
    {
        $record = json_decode((string) $request->input('justification_record_json'));
        $site = $record->{SysProps::_sn_site_id} ?? $record->site_id ?? null;

        return is_string($site) && $site === $request->attributes->get('snsec_site_id');
    }
}
