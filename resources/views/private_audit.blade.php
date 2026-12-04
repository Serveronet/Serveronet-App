@extends('layouts.app', ['banner' => 'Private Sites Audit Log', 'help_tag' => \App\Dicts\DocsMapping::sites_development])

@section('content')
    @if ($site_id)
        <div class="alert alert-info">
            Filtered to site <b style="font-family:monospace">{{ $site_id }}</b> —
            <a href="{{ domainRoute('admin_private_audit') }}">show all sites</a>
        </div>
    @endif

    @livewire('private-sites-audit-table', ['site_id' => $site_id])

    <livewire:auto-refresh tableName="private_sites_audit" />

    <a href="#top" class="ml-1 underline">Top</a>
@endsection
