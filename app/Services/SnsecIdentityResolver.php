<?php

namespace App\Services;

use App\Models\Site;
use App\Models\Visitor;

/* Resolves which local member identity to authenticate an SNSEC session with for a site. */
class SnsecIdentityResolver
{
    /** @return array{holder: Site|Visitor, visitor_id: string, verification_key_base64: string}|null */
    public static function identityForSite(Site $site): ?array
    {
        /* Site owner identity first (genesis host / owner node) */
        $owner = static::asOwner($site);
        if ($owner) {
            return $owner;
        }

        /* Any locally-held visitor identity that is a member of this site */
        $memberIds = RosterStore::memberIds($site->site_id);
        if (count($memberIds) > 1) {
            $visitors = Visitor::whereIn('visitor_id', $memberIds)
                ->whereNotNull('encrypted_seed')->orderBy('id')->get();
            foreach ($visitors as $visitor) {
                $identity = static::asVisitor($visitor);
                if ($identity) {
                    return $identity;
                }
            }
        }

        /* Bootstrap hint for freshly-enrolled members whose grants have not synced yet:
         * `sn:set-member-identity` records which local Visitor holds the member id.
         * The responder-side roster check stays the security boundary. */
        if (! RosterStore::hasGrantKnowledge($site->site_id) && $site->snsec_local_member_id) {
            $visitor = Visitor::where('visitor_id', $site->snsec_local_member_id)
                ->whereNotNull('encrypted_seed')->first();
            if ($visitor) {
                return static::asVisitor($visitor);
            }
        }

        return null;
    }

    protected static function asOwner(Site $site): ?array
    {
        if (empty($site->encrypted_seed)) {
            return null;
        }
        $keySet = (new PQCryptoService)->getKeySetFromSeed(base64_encode(decrypt($site->encrypted_seed)));
        if (! $keySet || $keySet->hashed_id !== $site->site_id) {
            return null;
        }

        return ['holder' => $site, 'visitor_id' => $site->site_id, 'verification_key_base64' => $keySet->verification_key_base64];
    }

    protected static function asVisitor(Visitor $visitor): ?array
    {
        if (empty($visitor->encrypted_seed)) {
            return null;
        }
        if (empty($visitor->verification_key_base64)) {
            $keySet = (new PQCryptoService)->getKeySetFromSeed(base64_encode(decrypt($visitor->encrypted_seed)));
            $visitor->verification_key_base64 = $keySet->verification_key_base64;
            $visitor->save();
        }

        return ['holder' => $visitor, 'visitor_id' => $visitor->visitor_id, 'verification_key_base64' => $visitor->verification_key_base64];
    }
}
