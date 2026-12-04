<?php

namespace App\Services;

use App\Models\Site;
use App\Models\VisitorRecord;
use Illuminate\Support\Collection;

/* Roster — a dynamic view over the site's grant records. Membership is not a new
 * record type: a visitor is a member of a private Site iff a live grant record names
 * them as grantee (revoked grants are the newer, tombstoned versions and do not count),
 * plus the site owner and site_Admin_Signers implicitly. */
class RosterStore
{
    public static function grants(string $site_id, bool $withTombstones = false): Collection
    {
        $query = VisitorRecord::where('site_id', $site_id)->where('is_grant_record', true);

        return $withTombstones ? $query->withTrashed()->orderBy('entity_updated')->get() : $query->orderBy('entity_updated')->get();
    }

    /* Grantee ids of live (non-tombstoned) grants. */
    public static function granteeIds(string $site_id): array
    {
        return VisitorRecord::where('site_id', $site_id)
            ->where('is_grant_record', true)
            ->whereNotNull('grantee_visitor_id')
            ->distinct()->pluck('grantee_visitor_id')->all();
    }

    public static function adminIds(string $site_id): array
    {
        $site = Site::whereSiteId($site_id)->first();
        if (! $site) {
            return [];
        }
        $config = (new SiteConfigService)->getSiteConfig($site);
        if (! $config) {
            return [];
        }

        return preg_split('/[ :;,]+/', (string) ($config->site_Admin_Signers ?? ''), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public static function memberIds(string $site_id): array
    {
        return array_values(array_unique(array_merge(
            [$site_id],
            static::adminIds($site_id),
            static::granteeIds($site_id)
        )));
    }

    public static function isMember(string $site_id, ?string $visitor_id): bool
    {
        if (! $visitor_id || ! \App\Http\H::isValidHashedId($visitor_id)) {
            return false;
        }

        /* Site owner: the site id IS the owner's identity */
        if ($visitor_id === $site_id) {
            return true;
        }

        if (in_array($visitor_id, static::adminIds($site_id), true)) {
            return true;
        }

        /* Grantee of at least one live grant record (soft-deleted tombstones do not count) */
        return VisitorRecord::where('site_id', $site_id)
            ->where('is_grant_record', true)
            ->where('grantee_visitor_id', $visitor_id)
            ->exists();
    }

    /* At least one membership grant (live or tombstoned) replicated locally: the grant
     * pipeline has spoken, so this node's roster view is informed. Counting tombstones
     * too prevents an all-revoked roster from regressing to cold-bootstrap mode. */
    public static function hasGrantKnowledge(string $site_id): bool
    {
        return VisitorRecord::withTrashed()
            ->where('site_id', $site_id)
            ->where('is_grant_record', true)
            ->exists();
    }

    /* Can this node evaluate membership at all (owner/admins derivable from a known
     * Site Definition, or grants replicated)? False only pre-bootstrap: the requester
     * then permits — but does not trust — a responder and limits the session. */
    public static function rosterEvaluable(string $site_id): bool
    {
        if (\App\Models\SiteDefinition::where('site_id', $site_id)->whereNotNull('site_config_json')->exists()) {
            return true;
        }

        return static::hasGrantKnowledge($site_id);
    }

    /* Admin UI / CLI view: one entry per grantee, aggregated over their grant records.
     * A grantee is "granted" iff at least one of their grant rows is currently live
     * (a newer tombstoned version flipped it off), "revoked" otherwise. */
    public static function rosterEntries(string $site_id): Collection
    {
        $entries = [];
        foreach (static::grants($site_id, withTombstones: true) as $row) {
            $grantee = $row->grantee_visitor_id ?: '(none)';
            if (! isset($entries[$grantee])) {
                $entries[$grantee] = ['visitor_id' => $grantee, 'state' => 'revoked', 'tables' => [], 'grants' => 0, 'last_update' => null];
            }
            $entries[$grantee]['grants']++;
            $entries[$grantee]['last_update'] = max((string) $entries[$grantee]['last_update'], (string) $row->entity_updated);
            if (! $row->trashed()) {
                $entries[$grantee]['state'] = 'granted';
                $entries[$grantee]['tables'][] = $row->table;
            }
        }

        /* Owner and admins are members by definition */
        foreach (static::adminIds($site_id) as $adminId) {
            if (! isset($entries[$adminId])) {
                $entries[$adminId] = ['visitor_id' => $adminId, 'state' => 'admin', 'tables' => [], 'grants' => 0, 'last_update' => null];
            }
        }
        if (! isset($entries[$site_id])) {
            $entries[$site_id] = ['visitor_id' => $site_id, 'state' => 'owner', 'tables' => [], 'grants' => 0, 'last_update' => null];
        }

        ksort($entries);

        return collect($entries);
    }
}
