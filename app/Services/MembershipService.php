<?php

namespace App\Services;

use App\Dicts\MessageTypes;
use App\Dicts\SysProps;
use App\Http\Consts;
use App\Http\H;
use App\Models\Site;
use App\Models\Visitor;
use App\Models\VisitorRecord;
use App\Models\VisitorRecordEnvelope;
use App\Support\SNSEC\Aead;
use Carbon\Carbon;

/* Membership + admission for Private Sites Lite. The roster is a view over the
 * site's existing grant records (RosterStore); enrolling a member = an admin
 * publishes a membership grant record, revoking = a newer tombstoned version of it.
 * isAdmitted is the single API used at every peer-facing gate; fail-closed. */
class MembershipService
{
    /* Sentinel table of a membership-only grant: it names no real site table, so
     * admitting a member never grants write rights on site content. */
    const MEMBERSHIP_TABLE = '_sn_membership';

    public static function isAdmitted(?string $site_id, ?string $visitor_id): bool
    {
        if (! $site_id || ! $visitor_id || ! H::isValidHashedId($visitor_id)) {
            return false;
        }

        /* Fail-closed rule: no usable AEAD → never host or serve private Sites */
        if (! Aead::usable()) {
            return false;
        }

        $site = Site::whereSiteId($site_id)->first();
        if (! $site || ! $site->is_private) {
            return false;
        }

        return RosterStore::isMember($site_id, $visitor_id);
    }

    public static function signerVerificationKey($signer): ?string
    {
        if ($signer instanceof Visitor) {
            return $signer->verification_key_base64;
        }
        if ($signer instanceof Site) {
            return (new PQCryptoService)->getKeySetFromSeed(base64_encode(decrypt($signer->encrypted_seed)))->verification_key_base64;
        }
        if (! empty($signer->verification_key_base64)) {
            return $signer->verification_key_base64;
        }

        return null;
    }

    public static function configForSigning(Site $site): object
    {
        return (new SiteConfigService)->getSiteConfig($site)
            ?? (object) ['_sn_site_id' => $site->site_id, 'site_Admin_Signers' => '', 'site_Is_Private' => true];
    }

    /* Enroll: publish a signed membership grant for the given visitor id. Rides the
     * existing grant-record pipeline (gossip, feeds, LWW, admin gating) unchanged. */
    public static function publishMembershipGrant(Site $site, $signer, string $granteeVisitorId, string $table = self::MEMBERSHIP_TABLE): array
    {
        if (! H::isValidHashedId($granteeVisitorId)) {
            return ['success' => false, 'message' => 'Not a valid visitor id: '.$granteeVisitorId];
        }

        $siteConfig = static::configForSigning($site);
        $signerId = $signer instanceof Site ? $signer->site_id : $signer->visitor_id;

        $adminRC = PermissionService::isSiteAdmin($signerId, $siteConfig);
        if (! $adminRC->is_site_admin) {
            return ['success' => false, 'message' => 'Signer is not a site admin. '.$adminRC->error_message];
        }

        $nowMicroString = Carbon::now()->format(Consts::visitorDataDateIdFormat);

        $record = [
            SysProps::_sn_table => $table,
            SysProps::_sn_site_id => $site->site_id,
            SysProps::_sn_signer => $signerId,
            SysProps::_sn_visitor_id => $signerId,
            SysProps::_sn_entity_id => $nowMicroString.'_'.$signerId,
            SysProps::_sn_entity_created => $nowMicroString,
            SysProps::_sn_entity_updated => $nowMicroString,
            SysProps::_sn_entity_deleted => null,
            SysProps::_sn_is_site_admin_locked => false,
            SysProps::_sn_is_grant_record => true,
            SysProps::_sn_grantee_visitor_id => $granteeVisitorId,
        ];

        $record_json = json_encode($record);
        $signature = (new PQCryptoService)->generateSignature($signer, $record_json);
        $signerVk = static::signerVerificationKey($signer);

        $envelope = [
            'record_json' => $record_json,
            'signature' => $signature,
            'signer_verification_key_base64' => $signerVk,
        ];

        static::storeGrantRow($site, json_decode($record_json), new VisitorRecordEnvelope($envelope));

        H::enqueueP2pMessage(MessageTypes::visitor_record, payload: $envelope, site_id: $site->site_id, priority: 20);

        AuditService::log(AuditService::EVENT_MEMBERSHIP_ENROLL, $site->site_id, $signerId, null, true,
            ['grantee' => $granteeVisitorId, 'table' => $table]);

        return ['success' => true, 'grantee' => $granteeVisitorId, 'table' => $table, 'envelope' => $envelope];
    }

    /* Revoke: publish the newer, tombstoned version of every live grant of the member.
     * Member nodes holding the newer deleted version refuse further requests. */
    public static function revokeMembership(Site $site, $signer, string $memberVisitorId): array
    {
        if (! H::isValidHashedId($memberVisitorId)) {
            return ['success' => false, 'message' => 'Not a valid visitor id: '.$memberVisitorId];
        }

        $siteConfig = static::configForSigning($site);
        $signerId = $signer instanceof Site ? $signer->site_id : $signer->visitor_id;

        $adminRC = PermissionService::isSiteAdmin($signerId, $siteConfig);
        if (! $adminRC->is_site_admin) {
            return ['success' => false, 'message' => 'Signer is not a site admin. '.$adminRC->error_message];
        }

        $grants = VisitorRecord::where('site_id', $site->site_id)
            ->where('is_grant_record', true)
            ->where('grantee_visitor_id', $memberVisitorId)
            ->get();

        if ($grants->isEmpty()) {
            return ['success' => false, 'message' => 'No live grant records for '.$memberVisitorId.' on this site.'];
        }

        $pq = new PQCryptoService;
        $signerVk = static::signerVerificationKey($signer);
        $tombstoned = 0;

        foreach ($grants as $grant) {
            $record = json_decode($grant->getAttributes()['record_json'] ?? '');
            if (! is_object($record)) {
                continue;
            }

            $nowMicroString = Carbon::now()->format(Consts::visitorDataDateIdFormat);
            $record->{SysProps::_sn_entity_updated} = $nowMicroString;
            $record->{SysProps::_sn_entity_deleted} = $nowMicroString;
            $record->{SysProps::_sn_signer} = $signerId;
            $record_json = json_encode($record);

            $signature = $pq->generateSignature($signer, $record_json);

            $grant->record_json = $record_json;
            $grant->signature = $signature;
            $grant->signer_verification_key_base64 = $signerVk;
            $grant->signer = $signerId;
            $grant->entity_updated = $nowMicroString;
            $grant->entity_deleted = $nowMicroString;
            $grant->updated_at = now();
            $grant->validated_at = now();
            $grant->deleted_at = now();
            $grant->save();

            $envelope = [
                'record_json' => $record_json,
                'signature' => $signature,
                'signer_verification_key_base64' => $signerVk,
            ];
            H::enqueueP2pMessage(MessageTypes::visitor_record, payload: $envelope, site_id: $site->site_id, priority: 20);

            $tombstoned++;
        }

        if ($tombstoned === 0) {
            return ['success' => false, 'message' => 'Revocation produced no tombstones.'];
        }

        AuditService::log(AuditService::EVENT_MEMBERSHIP_REVOKE, $site->site_id, $signerId, null, true,
            ['grantee' => $memberVisitorId, 'tombstones' => $tombstoned]);

        return ['success' => true, 'grantee' => $memberVisitorId, 'tombstones' => $tombstoned];
    }

    /* Local persistence of a membership grant row (mirrors the grant ingest shape:
     * never upserted into the per-site SQLite DB, like every grant record). */
    public static function storeGrantRow(Site $site, object $record, VisitorRecordEnvelope $envelope): void
    {
        $existing = VisitorRecord::where('entity_id', $record->{SysProps::_sn_entity_id})
            ->where('site_id', $site->site_id)
            ->withTrashed()
            ->first();

        if ($existing) {
            return;
        }

        $row = new VisitorRecord;
        $row->entity_id = $record->{SysProps::_sn_entity_id};
        $row->site_id = $site->site_id;
        $row->table = $record->{SysProps::_sn_table};
        $row->visitor_id = $record->{SysProps::_sn_visitor_id};
        $row->signer = $record->{SysProps::_sn_signer};
        $row->signer_verification_key_base64 = $envelope->signer_verification_key_base64;
        $row->signature = $envelope->signature;
        $row->record_json = $envelope->record_json;
        $row->is_grant_record = true;
        $row->grantee_visitor_id = $record->{SysProps::_sn_grantee_visitor_id};
        $row->entity_created = $record->{SysProps::_sn_entity_created};
        $row->entity_updated = $record->{SysProps::_sn_entity_updated};
        $row->entity_deleted = $record->{SysProps::_sn_entity_deleted} ?? null;
        $row->created_at = Carbon::createFromFormat(Consts::visitorDataDateIdFormat, $record->{SysProps::_sn_entity_created});
        $row->updated_at = now();
        $row->validated_at = now();
        $row->save();
    }
}
