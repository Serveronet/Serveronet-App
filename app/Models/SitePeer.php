<?php

namespace App\Models;

use App\Http\H;
use Illuminate\Database\Eloquent\Model;

/** Uses Archiving as soft deletes */
class SitePeer extends Model
{
    public static array $publicProperties = [
        'site_id',
        'client_address',
    ];

    public $fillable = [
        'client_address',
        'site_id',
        'source',
        'member_visitor_id',
        'member_verified_at', 
    ];

    public function peer()
    {
        return $this->hasOne(Peer::class, 'client_address', 'client_address');
    }

    public function scopeWhereSiteId($query, $site_id)
    {
        return $query->where('site_id', $site_id);
    }

    public function scopeWithoutSelf($query)
    {
        return $query->whereNotIn('client_address', H::getSelfAddresses());
    }

    public function scopeWithoutArchived($query)
    {
        return $query->whereNull('archived_at');
    }
    
    /* Record cryptographically-proven member presence at a dialable address.
     * Called on both sides of a verified SNSEC exchange: responder marks the admitted
     * requester, requester marks the roster-bound responder (concept Q9). */
    public static function noteMemberVerified(string $site_id, string $client_address, string $visitor_id): void
    {
        $client_address = H::a($client_address);

        /* Never self-mark: our own address is not a discovered peer */
        if (in_array($client_address, H::getSelfAddresses(), true)) {
            return;
        }

        $sitePeer = SitePeer::where(['site_id' => $site_id, 'client_address' => $client_address])->first();
        if (! $sitePeer) {
            $sitePeer = new SitePeer;
            $sitePeer->site_id = $site_id;
            $sitePeer->client_address = $client_address;
            $sitePeer->source = 'snsec';
        }
        $sitePeer->member_visitor_id = $visitor_id;
        $sitePeer->member_verified_at = now();
        $sitePeer->last_successfully_verified_at = now();
        $sitePeer->archived_at = null;
        $sitePeer->save();
    }
}
