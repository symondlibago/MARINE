import { useState } from "react";
import { Redirect } from "wouter";
import { Loader2 } from "lucide-react";
import LoginModal from "@/components/LoginModal";
import BookChooser from "./BookChooser";
import { authAPI, isAuthenticated } from "@/pages/api";
import { homeFor } from "@/lib/home";

/**
 * Routes staff through the EXISTING SPA login (the shared LoginModal +
 * authAPI / Sanctum token).
 *
 * Where they land depends on the account: the office gets the portal
 * dashboard, a vessel's master or cook gets their own ship's stores. This is
 * the only login screen, so it serves both.
 *
 * A COMPANY CAN BE NAMED IN THE ADDRESS
 *
 *   /portal/login?book=v1   the old company's books
 *   /portal/login?book=v2   MATRIA MARINE SERVICES (S) PTE LTD
 *
 * which is how a ship's crew are given a link straight into the books they
 * work in, rather than being asked a question they have no way of answering.
 * Without the parameter the chooser is shown as usual.
 *
 * It is safe for this to be in a URL. The parameter only decides which book is
 * ASKED for; the token still comes from the server's own /books/choose, which
 * grants or refuses it. A link cannot put somebody in a book the server would
 * not have put them in — see App\Support\Books.
 */

const BOOKS = ["v1", "v2"];

export default function PortalLogin() {
  // The account, held between signing in and choosing a book. Where somebody
  // lands depends on what kind of account it is, and that is only known once
  // they have signed in — so it waits here rather than being fetched again.
  const [signedIn, setSignedIn] = useState(null);
  const [opening, setOpening] = useState(false);
  const [error, setError] = useState("");

  const asked = (() => {
    const value = new URLSearchParams(window.location.search).get("book");
    return BOOKS.includes(value) ? value : null;
  })();

  const chosen = (() => {
    try { return localStorage.getItem("book"); } catch { return null; }
  })();

  /** Open the book named in the address, then go where the account belongs. */
  const openAsked = async (user) => {
    setOpening(true);

    try {
      await authAPI.chooseBook(asked);
      window.location.assign(homeFor(user));
    } catch (e) {
      // Falls back to the chooser rather than stranding them: the link may name
      // a book this account cannot open, and the question still has an answer.
      setError(e?.response?.data?.message ?? "Could not open those books.");
      setOpening(false);
    }
  };

  if (opening) {
    return (
      <div className="flex min-h-screen flex-col items-center justify-center gap-3 bg-slate-100">
        <Loader2 className="h-6 w-6 animate-spin text-[#28364b]" />
        <p className="text-sm text-slate-500">Opening the books…</p>
      </div>
    );
  }

  // Signed in, but no company chosen — either because they have only just
  // signed in, or because they arrived here from a refused request (a tab left
  // open while they switched company elsewhere). Either way the next step is
  // the same, so there is one path rather than two.
  if (isAuthenticated() && !chosen) {
    return (
      <BookChooser
        notice={error}
        onChosen={() => window.location.assign(signedIn ? homeFor(signedIn) : "/portal")}
      />
    );
  }

  // Already signed in AND in a company -> straight to the dashboard (relative
  // to /portal). A crew account that lands there is moved on by the portal's
  // own gate, which has the account to hand and this does not.
  if (isAuthenticated()) return <Redirect to="/" />;

  return (
    <div className="min-h-screen bg-slate-100">
      <LoginModal
        isOpen={true}
        onClose={() => window.location.assign("/")}
        onLoginSuccess={(user) => {
          setSignedIn(user);
          if (asked) openAsked(user);
        }}
      />
    </div>
  );
}
