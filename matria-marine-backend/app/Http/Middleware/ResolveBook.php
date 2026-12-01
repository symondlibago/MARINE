<?php

namespace App\Http\Middleware;

use App\Support\Books;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Decide which set of books this request reads and writes — once, up front.
 *
 * This is the whole of the switch. Nothing in this codebase names a database
 * connection of its own, so setting the default here carries every model,
 * every query builder and every report with it. The identity models are the
 * single exception and pin themselves to v1 (see Books::IDENTITY).
 *
 * IT FAILS CLOSED, AND THAT IS THE POINT
 *
 * The book comes from an ability on the access token. A token without one
 * resolves to nothing and the request is refused — there is deliberately no
 * default book. A default is precisely how a request that should have been
 * rejected ends up writing a 2027 invoice into the 2026 accounts, and nobody
 * finds out until the year is being closed.
 *
 * So: no ability, no work. The client is told to choose a book, which is a
 * state the frontend knows how to recover from.
 *
 * WHY NOT READ IT FROM THE REQUEST
 *
 * Because the request is the client's to write. A header, a query parameter or
 * a cookie can all be set by a stale tab, a cached fetch or anybody who opens
 * the network panel. The token's abilities are set by the server when it
 * issues the token and are part of what it verifies. Choosing a book therefore
 * means asking the server for a token for that book, which it grants or
 * refuses — not telling the server which book you have decided you are in.
 */
class ResolveBook
{
    public function handle(Request $request, Closure $next): Response
    {
        $book = Books::onToken($request->user()?->currentAccessToken());

        if (! $book) {
            return response()->json([
                'success' => false,
                'message' => 'Choose which company you are working in before continuing.',
                // The frontend watches for this code to send the person back
                // to the book chooser rather than showing a bare error.
                'code' => 'book_not_chosen',
                'books' => Books::LABELS,
            ], 409);
        }

        Books::use($book);

        return $next($request);
    }
}
