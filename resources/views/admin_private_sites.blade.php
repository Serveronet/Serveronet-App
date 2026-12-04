@extends('layouts.app', ['banner' => 'Private Sites', 'help_tag' => \App\Dicts\DocsMapping::sites_development])

@section('content')
    <div class="ms-2 me-2">

        @if (session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif

        @if (count($sites) == 0)
            <div class="alert alert-info">
                No private sites hosted by this client. Publish one with the <b>Private Site</b> checkbox on the
                Developed Sites page.
            </div>
        @endif

        @if ($site)
            <div class="alert alert-secondary">
                The roster of a Private Site is its <b>grant records</b>: anyone holding a live grant on this site is a
                member, plus the site owner and the <code>site_Admin_Signers</code>. <b>Revoking a member means issuing
                the newer, deleted (tombstoned) version of their grant record</b> — use the Revoke button below (or mark
                the grant deleted wherever you manage grants). Peer nodes that hold the newer deleted version stop
                admitting the former member; until the tombstone replicates, other members' nodes may still admit them.
            </div>

            <div class="h5">Roster — {{ $site->site_id }}</div>

            <table class="table table-striped table-sm">
                <thead>
                    <tr>
                        <th>Member</th>
                        <th>State</th>
                        <th>Grant tables</th>
                        <th>Grant records</th>
                        <th>Last update</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($roster as $entry)
                        <tr>
                            <td style="font-family:monospace">{{ $entry['visitor_id'] }}</td>
                            <td>{{ $entry['state'] }}</td>
                            <td>{{ implode(', ', $entry['tables']) ?: '—' }}</td>
                            <td>{{ $entry['grants'] }}</td>
                            <td>{{ $entry['last_update'] }}</td>
                            <td>
                                @if ($entry['state'] == 'granted')
                                    <form method="post" action="{{ domainRoute('admin_private_sites_revoke') }}"
                                        onsubmit="return confirm('Revoke this member? Their live grant records get tombstoned; nodes holding the newer deleted version will refuse them.');"
                                        style="display:inline">
                                        @csrf
                                        <input type="hidden" name="site_id" value="{{ $site->site_id }}">
                                        <input type="hidden" name="member_visitor_id" value="{{ $entry['visitor_id'] }}">
                                        <button type="submit" class="btn btn-sm btn-outline-danger">Revoke</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>

            <div class="row">
                <div class="col-md-6">
                    <div class="h6">Enroll a member (grant membership)</div>
                    <form method="post" action="{{ domainRoute('admin_private_sites_enroll') }}">
                        @csrf
                        <input type="hidden" name="site_id" value="{{ $site->site_id }}">
                        <div class="mb-2">
                            <input class="form-control" name="member_visitor_id" placeholder="Member visitor_id" maxlength="52">
                        </div>
                        <div class="input-group mb-2">
                            <input class="form-control" name="grant_table"
                                placeholder="Grant table (default: {{ \App\Services\MembershipService::MEMBERSHIP_TABLE }})">
                            <button type="submit" class="btn btn-outline-success">Enroll (publish grant)</button>
                        </div>
                        <p class="small text-muted mb-0">
                            Leaving the table blank grants a membership-only record (no table write rights). Naming a real
                            table (e.g. <code>posts</code>) doubles as that table's write grant.
                        </p>
                    </form>
                </div>
                <div class="col-md-6">
                    <div class="h6">Member bootstrap</div>
                    <p class="mb-2">
                        Generate a fresh member identity: only the <b>visitor_id</b> is needed here; the seed part is
                        handed to the member out-of-band (they add it in their client's Visitor identities). The member
                        node syncs its grant record like any other data, then handshakes as that identity.
                    </p>
                    <form method="post" action="{{ domainRoute('admin_private_sites_geninvite') }}">
                        @csrf
                        <input type="hidden" name="site_id" value="{{ $site->site_id }}">
                        <button type="submit" class="btn btn-outline-primary">Download new member identity</button>
                    </form>
                </div>
            </div>

            <div class="h6 mt-4">Audit log (last 50)</div>
            <table class="table table-sm">
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Event</th>
                        <th>Visitor</th>
                        <th>Address</th>
                        <th>Details</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($audit as $row)
                        <tr>
                            <td>{{ $row->created_at }}</td>
                            <td>{{ $row->event }}</td>
                            <td style="font-family:monospace">{{ $row->visitor_id }}</td>
                            <td>{{ $row->client_address }}</td>
                            <td><small>{{ \Illuminate\Support\Str::limit($row->details_json, 120) }}</small></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        @if (count($sites) > 1 || ($site && $sites->count() > 1))
            <div class="h6 mt-3">Switch site</div>
            @foreach ($sites as $s)
                <a class="btn btn-sm @if ($site && $s->site_id == $site->site_id) btn-secondary @else btn-outline-secondary @endif mb-1"
                    href="{{ domainRoute('admin_private_sites') }}?site_id={{ $s->site_id }}">{{ $s->site_id }}</a>
            @endforeach
        @endif
    </div>
@endsection
