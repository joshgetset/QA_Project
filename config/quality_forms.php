<?php

return [
    'drive' => [
        'folder_id' => env('QUALITY_FORMS_DRIVE_FOLDER_ID'),
        'project_number' => env('QUALITY_FORMS_DRIVE_PROJECT_NUMBER'),
        'picker_key' => env('QUALITY_FORMS_DRIVE_PICKER_KEY'),
    ],
    'office_binary' => env('QUALITY_FORMS_OFFICE_BINARY') ?: (PHP_OS_FAMILY === 'Windows'
        ? storage_path('app/quality-forms-runtime/libreoffice/program/soffice.com')
        : '/usr/bin/soffice'),
    'pdf_to_word_python' => env('QUALITY_FORMS_PDF_TO_WORD_PYTHON') ?: storage_path(
        'app/quality-forms-runtime/venv/'.(PHP_OS_FAMILY === 'Windows' ? 'Scripts/python.exe' : 'bin/python')
    ),
    'offices' => [
        '1' => 'VP',
        '2' => 'Management Review',
        '3' => 'Planning and Development',
        '4' => 'Registration and Enrolment',
        '5' => 'Registrar',
        '6' => 'Instruction',
        '7' => 'Graduate School',
        '8' => 'Research and Innovation',
        '9' => 'Journal Publication',
        '10' => 'ITSO',
        '11' => 'Extension Services',
        '12' => 'Student Affairs & Services',
        '13' => 'Medical and Dental',
        '14' => 'University Library',
        '15' => 'Guidance & Counseling',
        '16' => 'Procurement',
        '17' => 'Supply',
        '18' => 'Human Resource Management',
        '19' => 'MIS',
        '20' => 'Cashier',
        '21' => 'IGP',
        '22_A' => 'PPDMO',
        '22_B' => 'GENSO',
        '23' => 'Security',
        '24' => 'Document Control',
        '25' => 'Records Control',
        '26' => 'Quality Assurance',
        '27' => 'Internal Quality Audit',
        '28' => 'Internationalization',
        '29' => 'Finance',
        '30' => 'PASCOM',
    ],
    'importer_domain' => strtolower(trim((string) env('QUALITY_FORMS_IMPORTER_DOMAIN', ''))),
    'importers' => array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(',', (string) env('QUALITY_FORMS_IMPORTERS', ''))
    )),
];
