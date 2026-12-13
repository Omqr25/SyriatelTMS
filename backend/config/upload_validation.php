<?php

return [
    'qpdf' => env('QPDF_BINARY', PHP_OS_FAMILY === 'Windows' ? 'qpdf.exe' : '/usr/bin/qpdf'),
    'pages' => [
        'cv' => (int) env('PDF_CV_PAGES', 10),
        'national_id' => (int) env('PDF_ID_PAGES', 2),
        'academic_qualification' => (int) env('PDF_QUALIFICATION_PAGES', 5),
        'evidence' => (int) env('PDF_EVIDENCE_PAGES', 30),
        'personal_photo' => (int) env('PDF_PHOTO_PAGES', 1),
    ],
];
