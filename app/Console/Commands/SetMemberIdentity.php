<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\Visitor;
use Illuminate\Console\Command;

/* Member-side bootstrap hint: which locally-held identity was granted membership into a private site. */
class SetMemberIdentity extends Command
{
    protected $signature = 'sn:set-member-identity {site_id} {visitor_id}';

    protected $description = 'Mark a locally-held visitor as the member identity for a private site (for first handshake before the local grant records are synced).';

    public function handle(): int
    {
        $site = Site::whereSiteId($this->argument('site_id'))->first();
        if (! $site) {
            $this->error('No such site. Add it first (admin panel) so it can be recognized.');

            return self::FAILURE;
        }

        $visitor = Visitor::where('visitor_id', $this->argument('visitor_id'))->whereNotNull('encrypted_seed')->first();
        if (! $visitor) {
            $this->error('No local visitor seed for '.$this->argument('visitor_id'));

            return self::FAILURE;
        }

        $site->snsec_local_member_id = $visitor->visitor_id;
        $site->is_private = true;
        $site->save();

        $this->info('Site '.$site->site_id.' will handshake as '.$visitor->visitor_id);

        return self::SUCCESS;
    }
}
