@extends('layouts.app', ['banner' => 'Private Site Membership', 'help_tag' => \App\Dicts\DocsMapping::sites_development])

@section('content')
    <div class="ms-2 me-2">

        @if (session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        @if (session('error'))
            <div class="alert alert-danger">{{ session('error') }}</div>
        @endif

        <div class="alert alert-secondary">
            This page is the UI equivalent of <code>sn:set-member-identity</code>: it records <b>which locally-held
            Visitor identity</b> this client should present when handshaking a Private Site, and marks the site
            private. The responder-side roster check remains the security boundary — this hint only decides
            <i>which of your own identities</i> you connect with, before (or while) the site's grant records sync.
        </div>

        <div class="row">
            <div class="col-md-6">
                <div class="h6">Known site: assign member identity</div>
                <form method="post" action="{{ domainRoute('admin_private_sites_membership_assign') }}">
                    @csrf
                    <input type="hidden" name="create_shell" value="0">
                    <div class="mb-2">
                        <select class="form-select" name="site_id" required>
                            <option value="">— select site —</option>
                            @foreach ($sites as $s)
                                <option value="{{ $s->site_id }}">
                                    {{ $s->title ?: 'untitled' }} — {{ $s->site_id }}
                                    @if ($s->is_private) [private] @endif
                                    @if ($s->snsec_local_member_id) (handshakes as {{ substr($s->snsec_local_member_id, 0, 8) }}…) @endif
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="input-group mb-2">
                        <input class="form-control" name="visitor_id" list="local-visitors" placeholder="Member visitor_id (52 chars)"
                            maxlength="52" required>
                        <button type="submit" class="btn btn-outline-primary">Set Member Identity</button>
                    </div>
                </form>
            </div>

            <div class="col-md-6">
                <div class="h6">Unknown site: create shell + assign</div>
                <form method="post" action="{{ domainRoute('admin_private_sites_membership_assign') }}">
                    @csrf
                    <input type="hidden" name="create_shell" value="1">
                    <div class="mb-2">
                        <input class="form-control" name="site_id" placeholder="Site ID (52 chars)" maxlength="52" required>
                    </div>
                    <div class="input-group mb-2">
                        <input class="form-control" name="visitor_id" list="local-visitors"
                            placeholder="Member visitor_id (52 chars)" maxlength="52" required>
                        <button type="submit" class="btn btn-outline-primary">Add Shell &amp; Set Identity</button>
                    </div>
                </form>
                <p class="small text-muted">
                    Creates the site shell exactly like a first visit to its URL would (registered, ready to sync),
                    then marks it private and binds your member identity. Background replication takes it from there.
                </p>
            </div>
        </div>

        <datalist id="local-visitors">
            @foreach ($visitors as $v)
                <option value="{{ $v->visitor_id }}"></option>
            @endforeach
        </datalist>

        <div class="h6 mt-4">Current member identities</div>
        @if (count($hinted) == 0)
            <p class="text-muted">No site on this client has a member identity set yet.</p>
        @else
            <table class="table table-striped table-sm">
                <thead>
                    <tr>
                        <th>Site</th>
                        <th>Handshakes as</th>
                        <th>Private</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($hinted as $s)
                        <tr>
                            <td style="font-family:monospace">{{ $s->site_id }}</td>
                            <td style="font-family:monospace">{{ $s->snsec_local_member_id }}</td>
                            <td>{{ tfyn($s->is_private) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif

        <p class="mt-3">
            To <b>grant/revoke</b> membership for other identities (roster administration), use
            <a href="{{ domainRoute('admin_private_sites_ownership') }}">Private Sites Ownership</a>.
        </p>
    </div>
@endsection
