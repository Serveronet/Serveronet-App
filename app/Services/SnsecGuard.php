<?php

namespace App\Services;

use App\Models\CachedResource;
use App\Models\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/* Enforcement matrix — plaintext v1 surfaces refuse all private-site traffic,
 * and private-site chunk/file bytes are never disclosed or IPFS-published. */
class SnsecGuard
{
    public static function isPrivateSite(?string $siteId): bool
    {
        if (! $siteId) {
            return false;
        }
        $site = Site::whereSiteId($siteId)->first();

        return $site !== null && (bool) $site->is_private;
    }

    /* A cached chunk known to belong to a private site must not answer plaintext probes. */
    public static function chunkIsPrivate(?string $sha256): bool
    {
        if (! $sha256) {
            return false;
        }
        $res = CachedResource::where('sha256', $sha256)->first();

        return $res !== null && static::isPrivateSite($res->site_id);
    }

    /* Site declared inside a record payload (envelope object or array of envelopes). */
    public static function innerSiteId($jsonPayload): ?string
    {
        if (! is_string($jsonPayload) || $jsonPayload === '') {
            return null;
        }

        $decoded = json_decode($jsonPayload);
        if (! is_object($decoded) && ! is_array($decoded)) {
            return null;
        }

        $items = is_array($decoded) ? $decoded : [$decoded];
        foreach ($items as $item) {
            $item = (object) $item;
            if (! empty($item->record_json) && is_string($item->record_json)) {
                $record = json_decode($item->record_json);
                $site = $record->_sn_site_id ?? $record->site_id ?? null;
                if (is_string($site) && $site !== '') {
                    return $site;
                }
            }
            $site = $item->_sn_site_id ?? $item->site_id ?? null;
            if (is_string($site) && $site !== '') {
                return $site;
            }
        }

        return null;
    }

    /* True when the request must be rejected as plaintext private-site access. */
    public static function mustRefuse(Request $request, ?string $siteId): bool
    {
        if ($request->attributes->get('snsec_admitted')) {
            return false;
        }

        return static::isPrivateSite($siteId);
    }

    public static function forbidden(Request $request, ?string $siteId, string $surface): JsonResponse
    {
        AuditService::noteRejection(AuditService::EVENT_V1_REFUSAL, $siteId, null, $request->ip(), ['surface' => $surface]);

        return new JsonResponse([
            'success' => false,
            'message' => 'snsec_required',
        ], 403);
    }

    /* Existence probes get the uniform not-found answer. */
    public static function notFound(): JsonResponse //TODO Add debug detailed options
    {
        return new JsonResponse([
            'success' => false,
            'message' => 'not_found',
        ], 404);
    }
}
