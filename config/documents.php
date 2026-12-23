<?php

/*
| Documents (v1.56.0): the paperless archive. Files are kept on the private disk and served only through
| the app. Reading text needs programs on the server (the Docker image has them): `pdftotext` for PDFs with
| a text layer, `pdftoppm` + `tesseract` for scans, `tesseract` for pictures. Without them documents are
| stored and listed as usual; they are only not found by what is written in them.
*/
return [
    // the largest file one upload may have
    'max_upload_kb' => (int) env('DOCUMENTS_MAX_UPLOAD_KB', 51200),

    // pictures per scan, and the largest one (they arrive as JPEG, shrunk in the browser). 20 pages: PHP's default
    // `max_file_uploads` — more would be dropped by PHP before validation ever sees them
    'scan' => [
        'max_pages' => 20,
        'max_page_kb' => 8192,
    ],

    'text' => [
        // off: never run the programs below
        'enabled' => (bool) env('DOCUMENTS_TEXT', true),
        // tesseract language codes joined with "+": the ones not installed are left out
        'languages' => (string) env('DOCUMENTS_OCR_LANGUAGES', 'eng+deu'),
        // pages of a scanned PDF that are read (OCR takes a few seconds a page)
        'ocr_max_pages' => (int) env('DOCUMENTS_OCR_MAX_PAGES', 30),
        // seconds one program may run
        'timeout' => (int) env('DOCUMENTS_TEXT_TIMEOUT', 120),
        // characters kept per document
        'max_characters' => 500000,
    ],

    'binaries' => [
        'pdftotext' => env('DOCUMENTS_PDFTOTEXT', 'pdftotext'),
        'pdftoppm' => env('DOCUMENTS_PDFTOPPM', 'pdftoppm'),
        'tesseract' => env('DOCUMENTS_TESSERACT', 'tesseract'),
    ],

    // null: look for the programs on the server. A list (tests): exactly these are taken as installed.
    'tools' => null,
];
