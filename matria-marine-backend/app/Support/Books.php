<?php

namespace App\Support;

use App\Models\User;

/**
 * The two sets of books, and which one a request is working in.
 *
 * Matria renamed and re-registered: MATRIA MARINE SERVICES (S) PTE LTD is a
 * new legal entity under a new UEN, trading from 2027. The old company's work
 * does not stop on the 31st of December — there are orders still open and
 * invoices still unpaid — so both sets of books have to stay workable.
 *
 * ONE LOGIN, TWO BOOKS
 *
 * Staff sign in once. Identity lives in v1 and serves both: users, roles,
 * permissions and tokens are read from the v1 connection whatever book is
 * open, because they are the same people either way. Everything else — every
 * document, every figure, every item of stock — belongs to one book or the
 * other and must never cross.
 *
 * HOW THE CHOICE IS CARRIED, AND WHY NOT A HEADER
 *
 * After signing in, a person chooses a book and gets a NEW token carrying the
 * ability `book:v1` or `book:v2`. Every later request is resolved from that
 * ability, which the server issued and signed — not from a header, a cookie or
 * anything else the browser could be talked into sending.
 *
 * It matters. A stale tab, a cached request or a tampered client could all
 * claim the wrong book, and the cost of being wrong is 2027 invoices written
 * into 2026's accounts. The token cannot lie: to work in the other book you
 * ask for a token for it, and the server decides whether to issue one.
 *
 * FAIL CLOSED
 *
 * A token with no book ability resolves to NOTHING, and the middleware refuses
 * the request. There is deliberately no default. A default is how a request
 * that should have been rejected quietly writes to the wrong company.
 */
class Books
{
    /** The old company: everything traded up to the end of 2026. */
    public const V1 = 'v1';

    /** MATRIA MARINE SERVICES (S) PTE LTD, trading from 2027. */
    public const V2 = 'v2';

    /** How each book names itself on screen. */
    public const LABELS = [
        self::V1 => 'Matria Marine Services',
        self::V2 => 'Matria Marine Services (S) Pte Ltd',
    ];

    /**
     * The database connection a book's documents live on.
     *
     * Read from config rather than fixed here so the test suite can point both
     * books at one sqlite file. What the tests need to prove is the refusal to
     * work without choosing a book, and that identity stays put — neither
     * needs two physical databases.
     */
    public static function connection(string $book): string
    {
        return config("books.connections.{$book}") ?: 'mysql';
    }

    /**
     * The connection identity is always read from, whichever book is open.
     *
     * Users, roles, permissions and access tokens are shared — one login
     * serves both books — so they are pinned to this rather than following the
     * default. Pinned on the models themselves; see
     * App\Models\Concerns\OnIdentityConnection.
     */
    public static function identity(): string
    {
        return config('books.identity') ?: config('database.default');
    }

    /** The token ability that carries a book. */
    public static function ability(string $book): string
    {
        return 'book:'.$book;
    }

    public static function knows(?string $book): bool
    {
        return $book !== null && in_array($book, self::all(), true);
    }

    /** @return list<string> */
    public static function all(): array
    {
        return [self::V1, self::V2];
    }

    /**
     * The book this token was issued for, or null when it carries none.
     *
     * Null is the answer for a token minted before a book was chosen — the one
     * handed out by login itself — and the middleware turns it into a refusal.
     * Read straight off the token rather than from the request, because the
     * token is the only part of this the client cannot author.
     */
    public static function onToken(mixed $token): ?string
    {
        // Matched EXACTLY against the stored abilities, never through can().
        //
        // can() answers true for a token holding the wildcard '*', and '*' is
        // what Sanctum's createToken() grants by default — so a plain login
        // token would have resolved to v1 and quietly opened the old company's
        // books. The wildcard is "every ability this token was given", and a
        // book was not one of them. Nothing but the named ability counts.
        $abilities = is_object($token) && isset($token->abilities) && is_array($token->abilities)
            ? $token->abilities
            : [];

        foreach (self::all() as $book) {
            if (in_array(self::ability($book), $abilities, true)) {
                return $book;
            }
        }

        return self::assumedInTests();
    }

    /**
     * The book the test suite works in, and only the test suite.
     *
     * Nearly every feature test signs in with Sanctum::actingAs() and goes
     * straight to a business endpoint — they are testing invoices and stock,
     * not the book chooser. Making all 36 of them choose a book first would be
     * noise in 36 files and would test the chooser 36 times over.
     *
     * So under `php artisan test` they are taken to be in v1. The guard is
     * doubled on purpose: the environment must be `testing` AND the config
     * value must be set, and that value is set in phpunit.xml and nowhere
     * else. Setting BOOK_ASSUME in a real environment would do nothing.
     *
     * BooksTest clears it to prove the refusal actually refuses.
     */
    private static function assumedInTests(): ?string
    {
        if (! app()->environment('testing')) {
            return null;
        }

        $book = config('books.assume');

        return self::knows($book) ? $book : null;
    }

    /**
     * Point the application at a book.
     *
     * Sets the default connection, which is the whole of it: nothing in this
     * codebase names a connection of its own, so every model, every query
     * builder and every migration follows from here. The identity models are
     * the single exception and pin themselves.
     *
     * The R2 prefix goes with it, because attachment paths are built from
     * document ids — and document id 5 exists in both books. Without a prefix
     * the new company's files would be written over the old company's.
     */
    public static function use(string $book): void
    {
        abort_unless(self::knows($book), 500, "Unknown book [{$book}].");

        config([
            'database.default' => self::connection($book),
            // Read by every Storage::disk('r2') write; see the attachment
            // helpers. v1 keeps the bare prefix so paths already recorded in
            // its database still resolve — those are stored, not rebuilt.
            'filesystems.book_prefix' => $book === self::V1 ? '' : $book.'/',
            'books.current' => $book,
            // What the documents say at the bottom of the page.
            'procurement.company' => self::company($book),
        ]);
    }

    /**
     * The company details this book's documents are printed with.
     *
     * Every PDF in the system reads config('procurement.company') — the
     * quotation, the invoice, the purchase order, the delivery note, the
     * ration report. Overriding it here means all of them carry the right
     * registered name, UEN and bank account without a single blade template
     * or controller knowing that there is more than one company.
     *
     * Only what actually changed is overridden. The address, the phone and the
     * email are the same office, so v2 inherits them: anything left null in
     * config('books.companies') falls through to the values v1 has always
     * used. That matters when the office moves — one place to change it, not
     * two that can drift apart.
     *
     * @return array<string, mixed>
     */
    public static function company(string $book): array
    {
        // The pristine details, remembered before anything overrides them.
        //
        // Without this, opening v2 and then v1 in the same process would build
        // v1's footer from v2's values — because use() writes its answer back
        // into the very key this reads. Captured once, so the base is always
        // the environment's own and never a previous book's.
        if (! config()->has('books.base_company')) {
            config(['books.base_company' => config('procurement.company', [])]);
        }

        $overrides = array_filter(
            config("books.companies.{$book}", []),
            fn ($value) => $value !== null && $value !== ''
        );

        return $overrides + config('books.base_company');
    }

    /**
     * Where a book files its attachments on R2.
     *
     * Attachment paths are built from a document's id — `rfqs/5/`,
     * `payments/5/` — and document id 5 exists in BOTH books. One bucket, two
     * sets of documents, the same path: the new company's files would be
     * written straight over the old company's, and the old enquiry would then
     * show the new one's attachments.
     *
     * v1 keeps the bare path. Its attachments are already on R2 under it, and
     * the paths are STORED on each attachment row rather than rebuilt from the
     * id — so prefixing v1 now would orphan every file already filed. v2, with
     * nothing filed yet, goes under `v2/`.
     *
     * Call this on the way INTO a store(); never on the way out. Reading an
     * attachment uses the path recorded on its row, which already has whatever
     * prefix was in force when it was written.
     */
    public static function path(string $path): string
    {
        return config('filesystems.book_prefix', '').ltrim($path, '/');
    }

    /** Which book is open right now, if any. */
    public static function current(): ?string
    {
        $book = config('books.current');

        return self::knows($book) ? $book : null;
    }

    /**
     * Issue a token for a book, replacing any the caller already holds.
     *
     * The old tokens go deliberately: leaving a v1 token alive while handing
     * out a v2 one means two live sessions for one person in two sets of
     * books, and a tab left open on the wrong one. Choosing a book is a
     * decision about which company you are working for, so it takes effect
     * everywhere at once.
     */
    public static function issueToken(User $user, string $book): string
    {
        abort_unless(self::knows($book), 422, 'That is not one of the books.');

        $user->tokens()->delete();

        return $user->createToken('book:'.$book, [self::ability($book)])->plainTextToken;
    }
}
