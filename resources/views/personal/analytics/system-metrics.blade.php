@if (empty($system['metrics']))
    <p class="alert alert-secondary mb-0">No system metrics are currently available.</p>
@else
    <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3">
        <p class="small text-body-secondary mb-0">{{ $system['summary'] }}</p>
        <span class="badge qams-source-badge" data-source="{{ $system['source'] }}">{{ $system['source_label'] }}</span>
    </div>
    <div @class(['row g-3', 'row-cols-1 row-cols-md-3' => ($dashboardPanel ?? false), 'row-cols-1 row-cols-md-2 row-cols-xl-3' => !($dashboardPanel ?? false)])>
        @foreach ($system['metrics'] as $metric)
            <div class="col">
                <article class="card qams-ces-demographic-overview h-100">
                    <div class="card-body">
                        <span class="qams-metric-label">{{ $metric['label'] }}</span>
                        <strong class="d-block fs-4 mt-2">{{ $metric['value'] }}</strong>
                    </div>
                </article>
            </div>
        @endforeach
    </div>
@endif
