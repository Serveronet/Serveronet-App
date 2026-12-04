<?php

namespace App\Http\Controllers;

use App\Http\Consts;
use App\Http\H;
use App\Models\Site;
use App\Models\Visitor;
use App\Services\AuditService;
use App\Services\MembershipService;
use App\Services\PQCryptoService;
use App\Services\RosterStore;
use Illuminate\Http\Request;

/* Roster & membership administration surface: members are grantees, so enroll/revoke
 * publish grant records and their tombstones. Membership page mirrors sn:set-member-identity
 * (member-side local identity hint + shell site creation). */
class PrivateSitesAdminController extends Controller
{
    public function ownership(Request $request)
    {
        $sites = Site::where('is_private', true)->orderBy('site_id')->get();
        $site_id = $request->site_id ?? $sites->first()?->site_id;
        $site = $site_id ? Site::whereSiteId($site_id)->first() : null;

        $roster = $site ? RosterStore::rosterEntries($site->site_id) : collect();

        return view('admin_private_sites', compact('sites', 'site', 'roster'));
    }

    public function membership(Request $request)
    {
        $sites = Site::orderBy('site_id')->get(['site_id', 'title', 'is_private', 'snsec_local_member_id']);
        $visitors = Visitor::whereNotNull('encrypted_seed')->orderBy('visitor_id')->get(['visitor_id']);
        $hinted = $sites->whereNotNull('snsec_local_member_id');

        return view('admin_private_membership', compact('sites', 'visitors', 'hinted'));
    }

    public function membershipAssign(Request $request)
    {
        $request->validate([
            'site_id' => Consts::siteIdValidationRule,
            'visitor_id' => ['required', 'string', 'max:52'],
            'create_shell' => ['nullable', 'boolean'],
        ]);

        $visitor = Visitor::where('visitor_id', $request->visitor_id)
            ->whereNotNull('encrypted_seed')->first();
        if (! $visitor) {
            return back()->with('error', 'No local visitor seed for '.$request->visitor_id
                .' — import the member identity first (Visitors) or generate one.');
        }

        $site = Site::whereSiteId($request->site_id)->first();
        $createdShell = false;

        if (! $site) {
            if (! $request->boolean('create_shell')) {
                return back()->with('error', 'Site '.$request->site_id.' is not known. Tick "create site shell" to add it.');
            }

            /* Shell site exactly as a first visit would create it */
            $site = new Site;
            $site->site_id = $request->site_id;
            $site->is_published = true;
            if (H::isDevNode()) {
                $site->is_to_be_hosted = true;
            }
            $createdShell = true;
        }

        /* SetMemberIdentity semantics: local member hint + private flag */
        $site->snsec_local_member_id = $visitor->visitor_id;
        $site->is_private = true;
        $site->save();

        AuditService::log(AuditService::EVENT_ADMIN_ACTION, $site->site_id, $visitor->visitor_id, $request->ip(), true,
            ['action' => 'set_member_identity', 'created_shell' => $createdShell]);

        $note = RosterStore::hasGrantKnowledge($site->site_id)
            ? (RosterStore::isMember($site->site_id, $visitor->visitor_id)
                ? 'The local roster confirms this identity holds a grant; full tunnel access applies.'
                : 'Warning: replicated grants do not (yet) list this identity as a member — peers will refuse it until a grant record arrives.')
            : 'No grant records synced for this site yet — the hint drives the first handshake until membership replicates.';

        return redirect(domainRoute('admin_private_sites_membership'))
            ->with('success', ($createdShell ? 'Created site shell ' : '').'Site '.$site->site_id
                .' will handshake as '.$visitor->visitor_id.'. '.$note);
    }

    public function audit(Request $request)
    {
        $site_id = $request->site_id;

        return view('private_audit', ['site_id' => $site_id]);
    }

    public function enroll(Request $request)
    {
        $request->validate([
            'site_id' => ['required', 'string'],
            'member_visitor_id' => ['required', 'string', 'max:52'],
            'grant_table' => ['nullable', 'string', 'max:255'],
        ]);

        $site = Site::whereSiteId($request->site_id)->where('is_private', true)->first();
        if (! $site) {
            return back()->with('error', 'Unknown private site.');
        }

        $signer = $this->resolveSigner($request, $site);
        if (is_string($signer)) {
            return back()->with('error', $signer);
        }

        $result = MembershipService::publishMembershipGrant($site, $signer, $request->member_visitor_id,
            $request->grant_table ?: MembershipService::MEMBERSHIP_TABLE);
        if (! ($result['success'] ?? false)) {
            return back()->with('error', $result['message'] ?? 'Enrollment failed.');
        }

        AuditService::log(AuditService::EVENT_ADMIN_ACTION, $site->site_id, null, request()->ip(), true,
            ['action' => 'enroll', 'member' => $request->member_visitor_id]);

        return back()->with('success', 'Granted membership to '.$request->member_visitor_id
            .' — the grant record replicates like every other record and makes them a member.');
    }

    public function revoke(Request $request)
    {
        $request->validate([
            'site_id' => ['required', 'string'],
            'member_visitor_id' => ['required', 'string', 'max:52'],
        ]);

        $site = Site::whereSiteId($request->site_id)->where('is_private', true)->first();
        if (! $site) {
            return back()->with('error', 'Unknown private site.');
        }

        $signer = $this->resolveSigner($request, $site);
        if (is_string($signer)) {
            return back()->with('error', $signer);
        }

        $result = MembershipService::revokeMembership($site, $signer, $request->member_visitor_id);
        if (! ($result['success'] ?? false)) {
            return back()->with('error', $result['message'] ?? 'Revocation failed.');
        }

        AuditService::log(AuditService::EVENT_ADMIN_ACTION, $site->site_id, null, request()->ip(), true,
            ['action' => 'revoke', 'member' => $request->member_visitor_id]);

        return back()->with('success', 'Published '.$result['tombstones'].' grant tombstone(s). Nodes holding the newer deleted version reject the former member; the revocation itself spreads via normal replication.');
    }

    public function generateInvite(Request $request)
    {
        $pq = new PQCryptoService;
        $keySet = $pq->genKeySet();

        AuditService::log(AuditService::EVENT_ADMIN_ACTION, $request->site_id ?? null, null, request()->ip(), true, ['action' => 'gen_invite']);

        return response()->streamDownload(function () use ($keySet) {
            echo json_encode([
                'member_identity_seed_BASE64_KEEP_SECRET' => $keySet->base64_seed,
                'visitor_id_share_with_admin' => $keySet->hashed_id,
                'verification_key_base64' => $keySet->verification_key_base64,
                'note' => 'The visitor_id is the only value the site admin needs to grant membership.',
            ], JSON_PRETTY_PRINT);
        }, 'member_invite_'.$keySet->hashed_id.'.json', ['Content-Type' => 'application/json']);
    }

    protected function resolveSigner(Request $request, Site $site)
    {
        $signerId = $request->signer_visitor_id ?? null;

        if ($signerId) {
            $visitor = \App\Models\Visitor::where('visitor_id', $signerId)->whereNotNull('encrypted_seed')->first();
            if (! $visitor) {
                return 'No local seed for signer '.$signerId;
            }

            return $visitor;
        }

        if (! $site->encrypted_seed) {
            return 'Owner seed not held locally; pick a signer.';
        }

        return $site;
    }
}
