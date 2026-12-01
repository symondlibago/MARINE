<?php

return [

    /*
    |--------------------------------------------------------------------------
    | The two sets of books
    |--------------------------------------------------------------------------
    |
    | Matria renamed and re-registered: MATRIA MARINE SERVICES (S) PTE LTD is a
    | new legal entity under a new UEN, trading from 2027. The old company's
    | orders do not all close on the 31st of December, so both sets of books
    | stay workable — v1 to finish what is open, v2 for everything new.
    |
    | Which database each book reads is named here rather than in code, so the
    | test suite can point both at one sqlite file. The separation being tested
    | is the REFUSAL to work without choosing a book, and the pinning of
    | identity — neither of which needs two physical databases to prove.
    |
    */

    'connections' => [
        'v1' => env('BOOK_V1_CONNECTION', 'mysql'),
        'v2' => env('BOOK_V2_CONNECTION', 'mysql_v2'),
    ],

    /*
    | Where identity lives.
    |
    | Users, roles, permissions and access tokens are read from here whatever
    | book is open, so one login serves both. It is v1's database in production
    | — there is no third database — and the test connection under test.
    */

    'identity' => env('BOOK_IDENTITY_CONNECTION', 'mysql'),

    /*
    | The book the TEST SUITE works in. Ignored everywhere else.
    |
    | Feature tests sign in and go straight to an endpoint — they are testing
    | invoices and stock, not the book chooser. This saves 36 test files from
    | choosing a book first. App\Support\Books honours it only when the
    | application environment is `testing`, so setting it in a real environment
    | does nothing at all.
    */

    'assume' => env('BOOK_ASSUME'),

    /*
    | What each company calls itself, and the details its documents carry.
    |
    | v1's values come from the COMPANY_* environment it has always used, so
    | nothing about the old company's paperwork changes. v2 overrides only what
    | actually differs: the registered name, the UEN and the bank account.
    | Everything left null falls back to v1 — same address, same phone, same
    | email, because those did not change.
    */

    'companies' => [
        'v1' => [
            'name' => null,
            'uen' => null,
            'bank_name' => null,
            'bank_account' => null,
            'bank_swift' => null,
        ],
        'v2' => [
            'name' => env('V2_COMPANY_NAME', 'MATRIA MARINE SERVICES (S) PTE LTD'),
            'uen' => env('V2_COMPANY_UEN'),
            'bank_name' => env('V2_COMPANY_BANK_NAME', 'DBS BANK LTD'),
            'bank_account' => env('V2_COMPANY_BANK_ACCOUNT'),
            'bank_swift' => env('V2_COMPANY_BANK_SWIFT', 'DBSSSGSG'),
        ],
    ],

];
