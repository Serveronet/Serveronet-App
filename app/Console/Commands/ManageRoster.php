<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\Visitor;
use App\Services\MembershipService;
use App\Services\RosterStore;
use App\Support\SNSEC\Aead;
use Illuminate\Console\Command;

/* Roster management for private sites. The roster is derived from grant records, so
 * enroll publishes a membership grant and revoke tombstones the member's grants. */
class ManageRoster extends Command
{
    protected $signature = 'sn:manage-roster {site_id} {action=list|enroll|revoke}
        {--member= : visitor_id to enroll or revoke}
        {--table= : grant table for enroll (defaults to the membership sentinel)}
        {--signer= : admin visitor_id held locally; defaults to site owner seed}';

    protected $description = 'Inspect and change a private site roster (a view over its grant records).';

    public function handle(): int
    {
        $site_id = $this->argument('site_id');
        $site = Site::whereSiteId($site_id)->first();

        if (! $site || ! $site->is_private) {
            $this->error('Not a known private site: '.$site_id);

            return self::FAILURE;
        }

        $action = $this->argument('action');

        if ($action === 'list') {
            $rows = RosterStore::rosterEntries($site_id)->map(fn ($e) => [
                'member' => substr($e['visitor_id'], 0, 12).'…',
                'state' => $e['state'],
                'tables' => implode(',', (array) $e['tables']) ?: '-',
                'grants' => $e['grants'],
                'last_update' => $e['last_update'],
            ])->all();
            $this->table(array_keys($rows[0] ?? ['member' => '', 'state' => '', 'tables' => '', 'grants' => '', 'last_update' => '']), array_map(array_values(...), $rows));

            return self::SUCCESS;
        }

        if (! Aead::usable()) {
            $this->error('No AEAD available — refusing (fail-closed).');

            return self::FAILURE;
        }

        $memberId = $this->option('member');
        if (! $memberId) {
            $this->error('--member=<visitor_id> required.');

            return self::FAILURE;
        }

        $signer = $this->resolveSigner($site);
        if (! $signer) {
            return self::FAILURE;
        }

        if ($action === 'enroll') {
            $table = $this->option('table') ?: MembershipService::MEMBERSHIP_TABLE;
            $result = MembershipService::publishMembershipGrant($site, $signer, $memberId, $table);
            if (! ($result['success'] ?? false)) {
                $this->error($result['message'] ?? 'enrollment failed');

                return self::FAILURE;
            }
            $this->info('Granted membership to '.$memberId.' (table: '.$table.'). The grant record replicates to member nodes.');

            return self::SUCCESS;
        }

        /* action is enum-constrained to list|enroll|revoke */
        if ($action === 'revoke') {
            if (! RosterStore::isMember($site_id, $memberId)) {
                $this->error('Not a current member: '.$memberId);

                return self::FAILURE;
            }
            if (! $this->confirm('Revoke '.$memberId.'? This tombstones their grant records.')) {
                return self::SUCCESS;
            }
            $result = MembershipService::revokeMembership($site, $signer, $memberId);
            if (! ($result['success'] ?? false)) {
                $this->error($result['message'] ?? 'revocation failed');

                return self::FAILURE;
            }
            $this->info('Published '.$result['tombstones'].' grant tombstone(s). Nodes holding the newer deleted version stop admitting this member.');

            return self::SUCCESS;
        }

        return self::FAILURE;
    }

    protected function resolveSigner(Site $site): mixed
    {
        $signerId = $this->option('signer');
        if ($signerId) {
            $visitor = Visitor::where('visitor_id', $signerId)->whereNotNull('encrypted_seed')->first();
            if (! $visitor) {
                $this->error('No local admin visitor seed for: '.$signerId);

                return null;
            }

            return $visitor;
        }

        if (! $site->encrypted_seed) {
            $this->error('Owner seed not held locally; pass --signer=<admin visitor_id with local seed>.');

            return null;
        }

        return $site;
    }
}
