<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Books;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Cache;
use App\Mail\EmailUpdateOtpMail;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        $request->validate([
            'login' => 'required|string',   // username OR email
            'password' => 'required|string',
        ]);

        $login = trim($request->input('login'));
        $password = $request->input('password');

        // 1) Username is unique → a direct lookup. 2) Otherwise the handle is an
        // email, which several staff may share, so we check the password against
        // each active account on that email and sign in the one that matches.
        $candidates = User::where('is_active', true)
            ->where(function ($q) use ($login) {
                $q->where('username', $login)->orWhere('email', $login);
            })
            ->get();

        $user = $candidates->first(fn (User $u) => Hash::check($password, $u->password));

        if (! $user) {
            return response()->json(['success' => false, 'message' => 'Invalid credentials.'], 401);
        }

        // Signing in does NOT choose a set of books. The token handed out here
        // carries no book ability, so it can read the account and nothing else
        // — every business endpoint sits behind the 'book' middleware, which
        // refuses a token without one. The next call is /books/choose.
        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'success' => true,
            'user' => $this->payload($user),
            'access_token' => $token,
            'token_type' => 'Bearer',
            'books' => Books::LABELS,
        ]);
    }

    /**
     * Choose which company's books to work in, and get a token that says so.
     *
     * The book travels on the token rather than in a header, so the client
     * cannot claim to be in a book the server did not put it in — see the note
     * in App\Support\Books. Choosing replaces any token the caller already
     * held, which is deliberate: one person, one open book, no tab left behind
     * on the other company.
     */
    public function chooseBook(Request $request)
    {
        $request->validate([
            'book' => ['required', 'string', Rule::in(Books::all())],
        ]);

        $book = $request->string('book')->toString();
        $user = $request->user();

        return response()->json([
            'success' => true,
            'book' => $book,
            'label' => Books::LABELS[$book],
            'access_token' => Books::issueToken($user, $book),
            'token_type' => 'Bearer',
            'user' => $this->payload($user),
        ]);
    }

    public function logout(Request $request)
    {
        // Revoke the token that was used to authenticate the current request
        $request->user()->currentAccessToken()->delete();

        return response()->json(['success' => true, 'message' => 'Logged out successfully']);
    }

    public function user(Request $request)
    {
        return response()->json([
            'success' => true,
            'data' => $this->payload($request->user()),
        ]);
    }

    /**
     * The account as the SPA needs it, from both login and /user.
     *
     * One shape for both, because the client makes the same two decisions off
     * either one: which menu to draw, and where to land. Getting them from
     * different payloads is how a vessel account ends up sent to procurement
     * on login and to its own ship on a refresh.
     */
    private function payload(User $user): array
    {
        return array_merge($user->toArray(), [
            // The screens this person may open, so the menu shows only those.
            // The server enforces the same list on every request — this only
            // decides what is drawn.
            'pages' => \App\Support\PortalPages::visibleTo($user),
            // A master or a cook belongs to one ship and works nowhere else;
            // the office has no vessel and works across the fleet. The client
            // routes on this rather than matching role strings of its own.
            'scope' => \App\Support\Inventory\VesselAccess::scope($user),
            'rank' => \App\Support\Inventory\VesselAccess::RANKS[$user->role] ?? null,
            'vessel' => $user->vessel_id
                ? $user->vessel()->get(['id', 'name', 'is_active'])->first()
                : null,
        ]);
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();
        
        $validated = $request->validate([
            'name' => 'required|string|max:255',
        ]);

        $user->update([
            'name' => $validated['name'],
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Profile updated successfully',
            'user' => $user
        ]);
    }

    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $request->user()->update([
            'password' => Hash::make($request->password),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Password updated successfully'
        ]);
    }

    // --- NEW EMAIL UPDATE METHODS ---

    /**
     * Step 1: Validate password/new email and send OTP to CURRENT email.
     */
    public function initiateEmailUpdate(Request $request)
    {
        $request->validate([
            // Email is no longer unique (staff can share a mailbox), so no unique rule.
            'new_email' => ['required', 'email'],
            'password' => ['required', 'current_password'],
        ]);

        $user = $request->user();
        $otp = rand(100000, 999999);

        // Store OTP and New Email in Cache for 10 minutes
        // Key is specific to the user ID
        Cache::put('email_update_' . $user->id, [
            'new_email' => $request->new_email,
            'otp' => $otp
        ], 600);

        // Send OTP to the CURRENT email address
        Mail::to($user->email)->send(new EmailUpdateOtpMail($otp));

        return response()->json([
            'success' => true,
            'message' => 'OTP sent to your current email address.'
        ]);
    }

    /**
     * Step 2: Verify OTP and update the email.
     */
    public function completeEmailUpdate(Request $request)
    {
        $request->validate([
            'otp' => ['required', 'numeric', 'digits:6'],
        ]);

        $user = $request->user();
        $cachedData = Cache::get('email_update_' . $user->id);

        if (!$cachedData || $cachedData['otp'] != $request->otp) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid or expired OTP.'
            ], 422);
        }

        // Update the email
        $user->update([
            'email' => $cachedData['new_email']
        ]);

        // Clear the cache
        Cache::forget('email_update_' . $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Email updated successfully.',
            'user' => $user
        ]);
    }
}