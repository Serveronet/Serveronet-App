@extends('layouts.central', ['banner' => 'Changelog',
'help_tag' => App\Dicts\DocsMapping::about_serveronet,
])

@section('content')
        <main>
        <article class="news-block">
            <h2>Private Sites</h2>
            <span class="news-date">December 9, 2026</span>
            <div class="news-content">
                <p>Private Sites functionality added.</p>
            </div>
        </article>
        <article class="news-block">
            <h2>First version of Serveronet</h2>
            <span class="news-date">September 7, 2026</span>
            <div class="news-content">
                <p>First version of Serveronet is published. Alpha stage.</p>
            </div>
        </article>

    </main>
@endsection
