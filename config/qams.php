<?php

return [
    'refresh_interval' => 30,
    'short_names' => [
        'system-17' => 'CES',
        'human-resources' => 'HRMIS',
        'research-management' => 'RIES',
        'system-13' => 'GAD DB',
        'sustainability-planning' => 'Sustainability (Planning)',
    ],
    'categories' => [
        'academic' => ['name' => 'Academic Services', 'systems' => ['system-17']],
        'people' => ['name' => 'People & HR', 'systems' => ['human-resources']],
        'research' => ['name' => 'Research', 'systems' => ['research-management']],
        'health' => ['name' => 'Health', 'systems' => ['system-13']],
        'planning' => ['name' => 'Sustainability (Planning)', 'systems' => ['sustainability-planning']],
    ],
    'ces_analytics' => [
        'filters' => [
            'campus' => [],
            'college' => [],
            'program' => [],
            'year' => [],
            'semester' => [],
        ],
        'summary' => [
            ['key' => 'total-enrolled-students', 'label' => 'Total Enrolled Students', 'value' => null, 'icon' => 'ri ri-graduation-cap-line'],
            ['key' => 'graduating-enrollees', 'label' => 'Graduating Enrollees', 'value' => null, 'icon' => 'ri ri-award-line'],
            ['key' => 'already-graduated-students', 'label' => 'Already Graduated Students', 'value' => null, 'icon' => 'ri ri-medal-line'],
            ['key' => 'new-freshman', 'label' => 'New Freshman', 'value' => null, 'icon' => 'ri ri-user-add-line'],
        ],
        'demographics' => [
            ['key' => 'international-students', 'label' => 'International Students', 'icon' => 'ri ri-global-line', 'display' => 'gender', 'male' => null, 'female' => null],
            ['key' => '4ps-beneficiaries', 'label' => "4P's Beneficiaries", 'icon' => 'ri ri-hand-heart-line', 'display' => 'gender', 'male' => null, 'female' => null],
            ['key' => 'children-of-ofws', 'label' => 'Children of OFWs', 'icon' => 'ri ri-plane-line', 'display' => 'count', 'total' => null],
            ['key' => 'persons-deprived-of-liberty', 'label' => 'Persons Deprived of Liberty', 'icon' => 'ri ri-lock-line', 'display' => 'count', 'total' => null],
            ['key' => 'special-needs', 'label' => 'With Special Needs', 'icon' => 'ri ri-wheelchair-line', 'display' => 'count', 'total' => null],
            ['key' => 'working-students', 'label' => 'Working Students', 'icon' => 'ri ri-briefcase-line', 'display' => 'count', 'total' => null],
            ['key' => 'indigenous-people', 'label' => 'Indigenous People', 'icon' => 'ri ri-community-line', 'display' => 'count', 'total' => null],
            ['key' => 'solo-parents', 'label' => 'Solo Parents', 'icon' => 'ri ri-user-heart-line', 'display' => 'count', 'total' => null],
            ['key' => 'persons-with-disabilities', 'label' => 'Persons with Disabilities', 'icon' => 'ri ri-accessibility-line', 'display' => 'gender', 'male' => null, 'female' => null],
            ['key' => 'first-generation-learners', 'label' => 'First Generation Learners', 'icon' => 'ri ri-book-open-line', 'display' => 'gender', 'male' => null, 'female' => null],
            ['key' => 'financial-aid-recipients', 'label' => 'Students Receiving Financial Aid', 'icon' => 'ri ri-hand-heart-line', 'display' => 'count', 'financial' => true, 'total' => null, 'note' => 'Finalized registrations with a scholarship, TES, or UniFAST marker.'],
            ['key' => 'household-income', 'label' => 'Students with Reported Annual Income', 'icon' => 'ri ri-money-dollar-circle-line', 'display' => 'count', 'financial' => true, 'total' => null],
            ['key' => 'international-students-developing-countries', 'label' => 'International Students from Developing Countries', 'icon' => 'ri ri-global-line', 'display' => 'count', 'total' => null],
        ],
    ],
    'integrations' => [
        'ces' => \App\Services\Integrations\CesSystemIntegration::class,
    ],
    'systems' => [
        'system-17' => [
            'name' => 'Comprehensive Enrolment System',
            'description' => 'University enrolment and registration services',
            'icon' => 'ri ri-user-add-line',
            'integration' => 'ces',
            'endpoint' => env('QAMS_CES_API_URL'),
            'token' => env('QAMS_CES_API_TOKEN'),
            'sample_metrics' => [
                ['label' => 'Enrolled students', 'value' => '8,420'],
                ['label' => 'Active programs', 'value' => '42'],
            ],
        ],
        'human-resources' => [
            'name' => 'Human Resource Management System',
            'description' => 'Personnel records and human resource services',
            'icon' => 'ri ri-team-line',
            'endpoint' => env('QAMS_HR_API_URL'),
            'token' => env('QAMS_HR_API_TOKEN'),
            'sample_metrics' => [
                ['label' => 'University personnel', 'value' => '1,124'],
                ['label' => 'Pending leave requests', 'value' => '23'],
            ],
        ],
        'research-management' => [
            'name' => 'Research, Innovation, and Extension Services Management System',
            'description' => 'Research projects, innovation, and extension services',
            'icon' => 'ri ri-flask-line',
            'endpoint' => env('QAMS_RESEARCH_API_URL'),
            'token' => env('QAMS_RESEARCH_API_TOKEN'),
            'sample_metrics' => [
                ['label' => 'Active projects', 'value' => '87'],
                ['label' => 'Ongoing studies', 'value' => '29'],
            ],
        ],
        'system-13' => [
            'name' => 'Gender and Development System',
            'description' => 'Gender and development programs and activities',
            'icon' => 'ri ri-service-line',
            'endpoint' => env('QAMS_GENDER_AND_DEVELOPMENT_API_URL'),
            'token' => env('QAMS_GENDER_AND_DEVELOPMENT_API_TOKEN'),
            'sample_metrics' => [
                ['label' => 'GAD activities', 'value' => '267'],
                ['label' => 'Ongoing programs', 'value' => '21'],
            ],
        ],
        'sustainability-planning' => [
            'name' => 'Sustainability (Planning)',
            'description' => 'University sustainability planning and performance indicators',
            'icon' => 'ri ri-leaf-line',
            'endpoint' => env('QAMS_SUSTAINABILITY_PLANNING_API_URL'),
            'token' => env('QAMS_SUSTAINABILITY_PLANNING_API_TOKEN'),
            'sample_metrics' => [
                ['label' => 'Sustainability indicators', 'value' => '—'],
            ],
        ],
    ],
];
