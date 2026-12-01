<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Support\Books;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Two sets of books behind one login.
 *
 * The thing being proved here is not that switching works — it is that NOT
 * switching fails. A request that cannot say which company it is working in
 * must be refused, because the alternative is a 2027 invoice written quietly
 * into 2026's accounts and nobody finding out until the year is closed.
 *
 * @see App\Support\Books
 * @see App\Http\Middleware\ResolveBook
 */
class BooksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // phpunit.xml puts the rest of the suite in v1 so 36 test files do not
        // each have to choose a book. Here that would hide the very thing
        // under test, so it goes — these tests see production's behaviour.
        config(['books.assume' => null]);
    }

    private function admin(): User
    {
        Role::findOrCreate('super_admin', 'web');

        $user = User::factory()->create(['role' => 'super_admin', 'is_active' => true]);
        $user->assignRole('super_admin');

        return $user;
    }

    /**
     * Forget who the last request was, so the next one re-reads its token.
     *
     * The guard caches the resolved user for the life of the application, and
     * a feature test reuses one application across several requests — so
     * without this, a request made with a newly issued token is still seen as
     * the holder of the previous one. A real request does not have the problem
     * because it gets its own application; this only restores that.
     */
    private function forgetAuth(): void
    {
        $this->app['auth']->forgetGuards();
    }

    // ------------------------------------------------- the choice is required

    /**
     * Signing in does not choose a book, and the token it gives you cannot work.
     *
     * This is the central guarantee. Login proves who you are; it says nothing
     * about which company you are working for, so the token it issues reaches
     * no business endpoint at all.
     */
    public function test_a_login_token_cannot_reach_the_business_endpoints(): void
    {
        $user = $this->admin();
        $token = $user->createToken('auth_token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/portal/ping')
            ->assertStatus(409)
            ->assertJsonPath('code', 'book_not_chosen');
    }

    /** And the refusal tells the client how to recover rather than just failing. */
    public function test_the_refusal_names_the_books_to_choose_from(): void
    {
        $user = $this->admin();
        $token = $user->createToken('auth_token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/portal/ping')
            ->assertStatus(409)
            ->assertJsonPath('books.v1', Books::LABELS[Books::V1])
            ->assertJsonPath('books.v2', Books::LABELS[Books::V2]);
    }

    /**
     * There is no default book, and that is deliberate.
     *
     * A default is how a request that should have been rejected ends up
     * writing to the wrong company. If this test ever starts failing because
     * somebody added a fallback, the fallback is the bug.
     */
    public function test_there_is_no_default_book(): void
    {
        $this->assertNull(Books::onToken(null), 'a request with no token resolves to no book');
    }

    /**
     * The wildcard ability is not a book.
     *
     * Sanctum's createToken() grants `['*']` by default, and `$token->can()`
     * answers true to anything for a wildcard token. Resolving the book
     * through can() would therefore have let every plain login token open the
     * old company's books — the exact silent default this design exists to
     * avoid. The ability is matched exactly for that reason.
     */
    public function test_a_wildcard_token_carries_no_book(): void
    {
        $user = $this->admin();
        $user->createToken('auth_token');  // abilities: ['*']

        $token = $user->tokens()->first();

        $this->assertSame(['*'], $token->abilities, 'Sanctum still defaults to the wildcard');
        $this->assertTrue($token->can('book:v1'), 'and can() still answers true to it');
        $this->assertNull(Books::onToken($token), 'but it must NOT resolve to a book');
    }

    // ----------------------------------------------------- choosing a book

    public function test_choosing_a_book_issues_a_token_that_works(): void
    {
        $user = $this->admin();
        $login = $user->createToken('auth_token')->plainTextToken;

        $chosen = $this->withHeader('Authorization', 'Bearer '.$login)
            ->postJson('/api/books/choose', ['book' => 'v1'])
            ->assertOk()
            ->assertJsonPath('book', 'v1')
            ->json('access_token');

        $this->forgetAuth();

        $this->withHeader('Authorization', 'Bearer '.$chosen)
            ->getJson('/api/portal/ping')
            ->assertOk();
    }

    public function test_a_book_nobody_has_heard_of_is_refused(): void
    {
        $user = $this->admin();
        $login = $user->createToken('auth_token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$login)
            ->postJson('/api/books/choose', ['book' => 'v3'])
            ->assertStatus(422);
    }

    /**
     * Choosing a book retires the tokens you were holding.
     *
     * One person, one open book. Leaving the old token alive would mean a tab
     * left on the other company still able to write to it — which is exactly
     * the mix-up this whole arrangement exists to prevent.
     */
    public function test_choosing_a_book_retires_the_previous_token(): void
    {
        $user = $this->admin();
        $first = $user->createToken('auth_token')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$first)
            ->postJson('/api/books/choose', ['book' => 'v1'])
            ->assertOk();

        $this->forgetAuth();

        // The token used to make that call is gone.
        $this->withHeader('Authorization', 'Bearer '.$first)
            ->getJson('/api/user')
            ->assertUnauthorized();
    }

    // ------------------------------------------------------- what switches

    /** Opening a book points the whole application at that book's database. */
    public function test_opening_a_book_switches_the_default_connection(): void
    {
        config(['books.connections' => ['v1' => 'alpha', 'v2' => 'beta']]);

        Books::use(Books::V1);
        $this->assertSame('alpha', config('database.default'));

        Books::use(Books::V2);
        $this->assertSame('beta', config('database.default'));
    }

    /*
     * Whether the two books really are two databases is a question about the
     * deployed environment, not about this code — the suite points both at one
     * sqlite file on purpose. That check lives in books:copy-master, which
     * refuses to run when the two connections resolve to the same database,
     * and which runs against the real environment where it can tell.
     */

    /**
     * Attachment paths are kept apart.
     *
     * Document id 5 exists in both books, and attachments are filed under the
     * document's id — so without a prefix the new company's files would be
     * written over the old company's in the same R2 bucket.
     */
    public function test_the_two_books_file_their_attachments_separately(): void
    {
        Books::use(Books::V1);
        $v1 = config('filesystems.book_prefix');

        Books::use(Books::V2);
        $v2 = config('filesystems.book_prefix');

        $this->assertNotSame($v1, $v2, 'both books would write attachments to the same paths');
        $this->assertSame('', $v1, 'v1 keeps the bare prefix so its recorded paths still resolve');
    }

    /**
     * Identity is shared, so one login serves both books.
     *
     * Users, roles and tokens stay on the identity connection whichever book
     * is open. If they followed the default, opening v2 would look the
     * signed-in user up in v2's empty users table and throw them out.
     */
    public function test_identity_stays_put_when_the_book_changes(): void
    {
        $user = $this->admin();

        Books::use(Books::V2);

        $this->assertSame(Books::identity(), $user->getConnectionName());
        $this->assertSame(Books::identity(), (new \App\Models\PersonalAccessToken)->getConnectionName());
        $this->assertSame(Books::identity(), (new \App\Models\Role)->getConnectionName());
        $this->assertSame(Books::identity(), (new \App\Models\Permission)->getConnectionName());
    }

    // --------------------------------------------- what the documents say

    /**
     * Each book's documents carry that company's registered details.
     *
     * Every PDF reads config('procurement.company') — quotation, invoice,
     * purchase order, delivery note, ration report. Overriding it when the
     * book opens means all of them follow without a blade template or a
     * controller knowing there is more than one company.
     */
    public function test_each_book_prints_its_own_company_on_its_documents(): void
    {
        config([
            'procurement.company' => ['name' => 'OLD CO', 'uen' => 'OLD-UEN', 'phone' => '(65) 91295283'],
            'books.companies' => [
                'v1' => ['name' => null, 'uen' => null],
                'v2' => ['name' => 'NEW CO PTE LTD', 'uen' => 'NEW-UEN'],
            ],
        ]);

        Books::use(Books::V1);
        $this->assertSame('OLD CO', config('procurement.company.name'));
        $this->assertSame('OLD-UEN', config('procurement.company.uen'));

        Books::use(Books::V2);
        $this->assertSame('NEW CO PTE LTD', config('procurement.company.name'));
        $this->assertSame('NEW-UEN', config('procurement.company.uen'));
    }

    /**
     * What did not change is inherited, not restated.
     *
     * Same office, same phone, same email — only the registered name, the UEN
     * and the bank account differ. Leaving the rest to fall through means one
     * place to change the address when the office moves, instead of two that
     * drift apart.
     */
    public function test_v2_inherits_everything_that_did_not_change(): void
    {
        config([
            'procurement.company' => ['name' => 'OLD CO', 'phone' => '(65) 91295283', 'address' => '192 Pandan Loop'],
            'books.companies' => ['v1' => [], 'v2' => ['name' => 'NEW CO PTE LTD']],
        ]);

        Books::use(Books::V2);

        $this->assertSame('NEW CO PTE LTD', config('procurement.company.name'));
        $this->assertSame('(65) 91295283', config('procurement.company.phone'), 'same office, same phone');
        $this->assertSame('192 Pandan Loop', config('procurement.company.address'));
    }

    /**
     * Opening one book then the other does not leak the first one's details.
     *
     * use() writes its answer into the same config key company() reads from, so
     * without a remembered base the second call would build v1's footer out of
     * v2's values — and the old company's invoices would go out under the new
     * company's name and bank account.
     */
    public function test_switching_back_restores_the_old_companys_details(): void
    {
        config([
            'procurement.company' => ['name' => 'OLD CO', 'bank_account' => '0721307723'],
            'books.companies' => [
                'v1' => ['name' => null, 'bank_account' => null],
                'v2' => ['name' => 'NEW CO PTE LTD', 'bank_account' => '0721626160'],
            ],
        ]);

        Books::use(Books::V2);
        Books::use(Books::V1);

        $this->assertSame('OLD CO', config('procurement.company.name'));
        $this->assertSame(
            '0721307723',
            config('procurement.company.bank_account'),
            "the old company's invoices would be asking customers to pay the new company's account"
        );
    }

    /** Spatie resolves our pinned subclasses, not its own unpinned ones. */
    public function test_the_permission_package_uses_the_pinned_models(): void
    {
        $this->assertSame(\App\Models\Role::class, config('permission.models.role'));
        $this->assertSame(\App\Models\Permission::class, config('permission.models.permission'));
    }
}
