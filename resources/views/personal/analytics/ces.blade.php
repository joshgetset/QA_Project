    <div class="qams-ces-analytics" data-ces-analytics data-ces-analytics-url="{{ route('qams.ces.analytics') }}" data-dashboard-panel="{{ ($dashboardPanel ?? false) ? 'true' : 'false' }}" data-dashboard-campus="{{ $dashboardCampus ?? '' }}" data-dashboard-year="{{ $dashboardYear ?? '' }}">
    <p class="alert" data-ces-analytics-status role="status" aria-live="polite" hidden></p>
    <section class="mb-12" aria-label="Filter enrollment analytics" @if (($dashboardPanel ?? false)) data-local-analytics-filters @endif>
        <div class="row g-3">
                @foreach (['campus' => 'Campus', 'college' => 'Faculty', 'program' => 'Program', 'year' => 'Academic Year', 'semester' => 'Semester'] as $filterKey => $filterLabel)
                    <div class="col-12 col-md-6 col-xl">
                        <label class="form-label qams-ces-filter-label" for="ces-filter-{{ $filterKey }}">
                            <i class="icon-base {{ ['campus' => 'ri ri-building-2-line', 'college' => 'ri ri-government-line', 'program' => 'ri ri-graduation-cap-line', 'year' => 'ri ri-calendar-2-line', 'semester' => 'ri ri-calendar-event-line'][$filterKey] }} me-1" aria-hidden="true"></i>{{ $filterLabel }}
                        </label>
                        <select class="form-select qams-ces-filter-select" id="ces-filter-{{ $filterKey }}" data-ces-filter="{{ $filterKey }}">
                            <option value="">{{ ['campus' => 'All Campuses', 'college' => 'All Faculties', 'program' => 'All Programs', 'year' => 'Latest Academic Year', 'semester' => 'Latest Semester'][$filterKey] }}</option>
                            @if (($dashboardPanel ?? false) && in_array($filterKey, ['campus', 'year'], true) && filled($filterKey === 'campus' ? ($dashboardCampus ?? null) : ($dashboardYear ?? null)))
                                <option value="{{ $filterKey === 'campus' ? $dashboardCampus : $dashboardYear }}" selected>{{ $filterKey === 'campus' ? $dashboardCampus : $dashboardYear }}</option>
                            @endif
                            @foreach ($cesAnalytics['filters'][$filterKey] as $option)
                                <option value="{{ $option['value'] }}">{{ $option['label'] }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
        </div>
    </section>

    <section @class(['row g-3', 'row-cols-1 row-cols-md-3' => ($dashboardPanel ?? false), 'row-cols-1 row-cols-md-2 row-cols-xl-4' => !($dashboardPanel ?? false)]) aria-label="Enrollment metrics">
        @foreach ($cesAnalytics['summary'] as $metric)
            @if (($dashboardPanel ?? false) && $metric['key'] === 'total-enrolled-students')
                <span class="visually-hidden" data-ces-summary="{{ $metric['key'] }}"></span>
                @continue
            @endif
            <div class="col">
                <article class="card qams-summary-card qams-analytics-summary-card {{ $metric['key'] === 'total-enrolled-students' ? 'qams-analytics-summary-primary' : '' }} h-100">
                    <div class="card-body">
                        <span class="qams-summary-icon"><i class="icon-base {{ $metric['icon'] }}" aria-hidden="true"></i></span>
                        <span class="qams-summary-label">{{ ($dashboardPanel ?? false) ? (['graduating-enrollees' => 'Graduating Students', 'already-graduated-students' => 'Total Graduates', 'new-freshman' => 'First-Year Student Enrollment'][$metric['key']] ?? $metric['label']) : $metric['label'] }}</span>
                        <strong class="qams-summary-value" data-ces-summary="{{ $metric['key'] }}">—</strong>
                    </div>
                </article>
            </div>
        @endforeach
    </section>

    <section class="row g-3 mt-3" aria-label="Enrollment overview">
        <div class="col-12 col-lg-5 col-xl-4">
            <article class="card qams-ces-demographic-overview h-100">
                <div class="card-body">
                    <h6 class="card-title mb-2">{{ ($dashboardPanel ?? false) ? 'Sex-Disaggregated Enrollment' : 'Overall Student Gender' }}</h6>
                    <p class="small text-body-secondary mb-0" data-ces-student-gender-status>Loading student gender data…</p>
                    <div data-ces-student-gender-chart hidden></div>
                </div>
            </article>
        </div>
        <div class="col-12 col-lg-7 col-xl-8">
            <article class="card qams-ces-demographic-overview h-100">
                <div class="card-body">
                    <h6 class="card-title mb-2">Enrollment Trend</h6>
                    <p class="small text-body-secondary mb-0" data-ces-enrollment-trend-status>Loading enrollment trend…</p>
                    <div data-ces-enrollment-trend-chart hidden></div>
                </div>
            </article>
        </div>
    </section>

    <div class="qams-analytics-section mb-3">
        <h5 class="qams-ces-section-title mb-1">Student Demographics</h5>
        <p class="mb-0 text-body-secondary">Student counts and gender breakdowns where available.</p>
    </div>

    <section class="card qams-ces-demographic-overview" data-ces-demographic-overview aria-label="Student demographics comparison">
        <div class="card-body">
            <h6 class="card-title mb-3" data-ces-overview-title>Student counts per group</h6>
            <div class="qams-ces-demographic-overview-chart" data-ces-overview-chart></div>
        </div>
    </section>
    <section class="qams-analytics-section" aria-labelledby="ces-financial-title">
        <h5 class="qams-ces-section-title mb-1" id="ces-financial-title">Financial Demographics</h5>
        <p class="mb-3 text-body-secondary">Student counts for financial aid and reported annual income.</p>
        <div class="qams-ces-demographic-overview qams-ces-financial-panel rounded">
            <div class="card-body">
                <p class="text-body-secondary mb-0" data-ces-financial-loading>Loading financial demographics&hellip;</p>
                <div data-ces-financial-content hidden>
                    <div data-ces-financial-chart></div>
                    <ul class="list-unstyled d-flex flex-wrap justify-content-center gap-3 small mb-0"
                        data-ces-financial-legend aria-label="Financial demographics chart legend" hidden></ul>
                </div>
            </div>
        </div>
    </section>
</div>
