@extends('layouts/contentNavbarLayout')

@section('title', 'University Executive Dashboard')

@section('page-style')
@vite(['resources/assets/css/custom/dashboard.css'])
@endsection

@section('page-script')
@vite(['resources/assets/js/qams-dashboard.js', 'resources/assets/js/dashboard-analytics-panels.js'])
@endsection

@section('content')
@php
    $systemsByKey = collect($systems)->keyBy('key');
    $prioritySystems = [
        'system-17' => ['label' => 'Students Enrolled', 'caption' => 'CES'],
        'human-resources' => ['label' => 'University personnel', 'caption' => 'HRMIS'],
        'system-13' => ['label' => 'Gender Responsive Proposals', 'caption' => 'SAGA/GAD DB', 'metricLabel' => 'Total Gender Responsive Proposals'],
        'research-management' => ['label' => 'Active Research and Extension Projects', 'caption' => 'RIES'],
    ];
    $priorityMetrics = [];
    foreach ($prioritySystems as $key => $definition) {
        $system = $systemsByKey->get($key);
        $metrics = collect($system['metrics'] ?? []);
        $metric = match ($key) {
            'system-17' => $metrics->first(fn ($metric) => preg_match('/^total enrolled students \(ay \d{4}-\d{4}\)$/iD', trim($metric['label'] ?? '')) === 1),
            'system-13' => $metrics->first(fn ($metric) => strcasecmp(trim($metric['label'] ?? ''), $definition['metricLabel']) === 0),
            default => $metrics->first(),
        };
        $priorityMetrics[] = [
            'key' => $key,
            'label' => $definition['label'],
            'metricLabel' => $definition['metricLabel'] ?? null,
            'caption' => $definition['caption'],
            'value' => $key === 'human-resources' ? null : ($metric['value'] ?? null),
            'icon' => $system['icon'] ?? 'ri ri-bar-chart-line',
            'url' => $system ? route('qams.system', ['system' => \Illuminate\Support\Str::slug($system['name'])]) : null,
            'sourceLabel' => $key === 'human-resources' ? 'Loading warehouse snapshot' : ($system['source_label'] ?? 'Unavailable'),
        ];
    }
    $sustainability = $systemsByKey->get('sustainability-planning');
    $energyMetric = collect($sustainability['metrics'] ?? [])->first(
        fn ($metric) => strcasecmp(trim($metric['label'] ?? ''), 'Total Energy Consumption') === 0
    );
    $overviewMetrics = [
        [
            'key' => 'welcome', 'label' => 'Hello,', 'value' => auth()->user()->name,
            'caption' => 'Manage system dashboards and review analytics.', 'icon' => 'ri ri-user-smile-line', 'primary' => true,
        ],
        [
            'key' => 'sustainability-planning', 'label' => 'University Energy Consumption',
            'metricLabel' => 'Total Energy Consumption', 'value' => $energyMetric['value'] ?? null,
            'caption' => $energyMetric ? 'Sustainability (Planning)' : 'No data available',
            'icon' => 'ri ri-lightbulb-flash-line',
            'url' => $sustainability ? route('qams.system', ['system' => \Illuminate\Support\Str::slug($sustainability['name'])]) : null,
            'sourceLabel' => $sustainability['source_label'] ?? 'Unavailable',
        ],
    ];
@endphp
<main
    id="dashboard-top"
    class="qams-dashboard"
    data-qams-dashboard
    data-systems-url="{{ route('qams.systems') }}"
>
    <header class="qams-dashboard-header">
        <div>
            <h4 class="mb-1 text-primary">University Executive Dashboard</h4>
            <p class="mb-0 text-body-secondary">Hover over or select a card to explore detailed analytics for its category.</p>
        </div>
        <div class="qams-dashboard-controls">
            <span class="small text-body-secondary" data-dashboard-checked-at data-checked-at="{{ now()->toIso8601String() }}">
                Last checked {{ now()->format('g:i:s A') }}
            </span>
            <button type="button" class="btn btn-primary" data-refresh-systems>
                <i class="icon-base ri ri-refresh-line me-1"></i>
                Refresh
            </button>
        </div>
    </header>

    <section class="qams-dashboard-filters row g-3 mt-3" aria-label="Filters for system analytics" data-dashboard-filters>
        <div class="col-12 col-md-6">
            <label class="form-label qams-ces-filter-label" for="dashboard-campus">
                <i class="icon-base ri ri-building-2-line me-1" aria-hidden="true"></i>Campus
            </label>
            <select class="form-select qams-ces-filter-select" id="dashboard-campus" data-dashboard-filter="campus">
                <option value="">All Campuses</option>
                @foreach (config('ces.campuses', []) as $campusKey => $campus)
                    <option value="{{ $campusKey }}" @selected(request('campus') === $campusKey)>{{ $campus['name'] }}</option>
                @endforeach
            </select>
        </div>
        <div class="col-12 col-md-6">
            <label class="form-label qams-ces-filter-label" for="dashboard-year">
                <i class="icon-base ri ri-calendar-2-line me-1" aria-hidden="true"></i>Year
            </label>
            <select class="form-select qams-ces-filter-select" id="dashboard-year" data-dashboard-filter="year">
                <option value="" @selected(!request('year'))>Latest Available Year</option>
                @if (request('year'))
                    <option value="{{ request('year') }}" selected>{{ request('year') }}</option>
                @endif
            </select>
        </div>
    </section>

    <div class="alert alert-warning qams-refresh-alert mt-3" role="status" aria-live="polite" data-refresh-alert hidden></div>

    <section class="qams-summary-cards" aria-label="University system metrics">
        @foreach ([$overviewMetrics, $priorityMetrics] as $metricRow)
            <div @class(['row g-3', 'qams-summary-metric-row mt-0' => $loop->last])>
                @foreach ($metricRow as $metric)
                    <div @class([
                        'col-12 col-md-6 col-xl-9' => $loop->parent->first && ($metric['key'] ?? null) === 'welcome',
                        'col-12 col-md-6 col-xl-3' => $loop->parent->first && ($metric['key'] ?? null) !== 'welcome',
                        'col-12 col-sm-6 col-xl-3' => $loop->parent->last,
                    ])>
                        @if ($metric['url'] ?? null)
                            <a class="qams-system-card-link" href="{{ $metric['url'] }}" title="{{ $metric['sourceLabel'] }}">
                        @endif
                        <article @class(['card qams-summary-card h-100', 'qams-summary-primary' => $metric['primary'] ?? false, 'qams-summary-greeting' => ($metric['key'] ?? null) === 'welcome'])>
                            @if (($metric['key'] ?? null) === 'welcome')
                                <img class="qams-greeting-overlay" src="{{ asset('assets/img/custom/whiteStripe.png') }}" alt="" aria-hidden="true" />
                                <div class="qams-greeting-figure" aria-hidden="true">
                                    <img class="qams-greeting-person" src="{{ asset('assets/img/custom/tikarol.png') }}" alt="" />
                                </div>
                            @endif
                            <div class="card-body">
                                @unless (($metric['key'] ?? null) === 'welcome')
                                    <span class="qams-summary-icon" aria-hidden="true"><i class="icon-base {{ $metric['icon'] }}"></i></span>
                                @endunless
                                @if (($metric['key'] ?? null) === 'welcome')
                                    <div class="qams-greeting-line">
                                        <span class="qams-greeting-hello">Hello,</span>
                                        <strong class="qams-greeting-name">{{ $metric['value'] }}</strong>
                                    </div>
                                @else
                                    <span class="qams-summary-label">{{ $metric['label'] }}</span>
                                @endif
                                @if (($metric['key'] ?? null) === 'human-resources')
                                    <strong class="qams-summary-value" data-university-personnel>Loading...</strong>
                                @elseif (isset($metric['key']))
                                    @unless (($metric['key'] ?? null) === 'welcome')
                                        <strong class="qams-summary-value" @if ($metric['metricLabel']) data-summary-metric-label="{{ $metric['metricLabel'] }}" @endif data-summary-value-for="{{ $metric['key'] }}">{{ $metric['value'] ?? '-' }}</strong>
                                    @endunless
                                @elseif (($metric['key'] ?? null) !== 'welcome')
                                    <strong class="qams-summary-value">{{ $metric['value'] ?? '-' }}</strong>
                                @endif
                                @unless ($loop->parent->last)
                                    <span class="qams-summary-caption">{{ $metric['caption'] }}</span>
                                @endunless
                            </div>
                        </article>
                        @if ($metric['url'] ?? null)
                            </a>
                        @endif
                    </div>
                @endforeach
            </div>
        @endforeach
    </section>

    @foreach ([
        'system-17' => 'Student Enrollment and Academic Profile',
        'human-resources' => 'Human Resources and Workforce Profile',
        'system-13' => 'Gender and Development Profile',
        'research-management' => 'RIES Analytics',
        'sustainability-planning' => 'Sustainability (Planning)',
    ] as $systemKey => $analyticsTitle)
        <section class="qams-analytics-section" aria-label="{{ $analyticsTitle }}">
            <h5 class="qams-ces-section-title mb-3">{{ $analyticsTitle }}</h5>
            <div class="qams-dashboard-analytics-panel" data-analytics-panel="{{ $systemKey }}" data-panel-url="{{ route('dashboard.analytics-panel', ['system' => $systemKey]) }}" aria-live="polite" aria-busy="true">
                <p class="text-body-secondary">Loading analytics...</p>
            </div>
        </section>
    @endforeach
    <a class="qams-back-to-top" href="#dashboard-top" data-back-to-top aria-label="Back to top" title="Back to top" hidden>
        <i class="icon-base ri ri-arrow-up-line" aria-hidden="true"></i>
    </a>
</main>@endsection
