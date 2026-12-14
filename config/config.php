<?php

declare(strict_types=1);

return [
    'name' => 'LibrarySystem',
    'ebooks' => [
        'disk' => 'library',
        'max_upload_kilobytes' => (int) env('LIBRARY_EBOOK_MAX_KB', 92160),
        'reader_url_minutes' => (int) env('LIBRARY_READER_URL_MINUTES', 60),
        'download_url_minutes' => (int) env('LIBRARY_DOWNLOAD_URL_MINUTES', 5),
        'takedown_email' => env('LIBRARY_TAKEDOWN_EMAIL'),
    ],
    'holds' => [
        'pickup_window_days' => (int) env('LIBRARY_HOLD_PICKUP_DAYS', 3),
        'max_active_holds_per_patron' => (int) env('LIBRARY_MAX_ACTIVE_HOLDS', 5),
    ],
    'notifications' => [
        'due_soon_days' => (int) env('LIBRARY_DUE_SOON_DAYS', 2),
        'license_expiry_days' => (int) env('LIBRARY_LICENSE_EXPIRY_DAYS', 30),
    ],
    'research_integrity' => [
        'auto_scan_on_submit' => (bool) env('LIBRARY_RESEARCH_AUTO_SCAN', false),
        // External citation providers can receive research titles, references and DOIs.
        'external_citation_lookup' => (bool) env('LIBRARY_RESEARCH_EXTERNAL_CITATIONS', false),
        'mailto' => env('LIBRARY_SCHOLARLY_MAILTO'),
        'max_references_to_verify' => (int) env('LIBRARY_MAX_REFS_VERIFY', 15),
        'external_driver' => (string) env('LIBRARY_PLAGIARISM_DRIVER', 'none'),
        'core' => [
            'api_key' => env('LIBRARY_CORE_API_KEY'),
            'base_url' => env('LIBRARY_CORE_BASE_URL', 'https://api.core.ac.uk/v3'),
        ],
        'copyleaks' => [
            'email' => env('LIBRARY_COPYLEAKS_EMAIL'),
            'api_key' => env('LIBRARY_COPYLEAKS_API_KEY'),
            'sandbox' => (bool) env('LIBRARY_COPYLEAKS_SANDBOX', false),
            'webhook_secret' => env('LIBRARY_COPYLEAKS_WEBHOOK_SECRET'),
        ],
    ],
];
