import { useState } from "react";
import { Redirect } from "wouter";
import LoginModal from "@/components/LoginModal";
import BookChooser from "./BookChooser";
import { isAuthenticated } from "@/pages/api";
import { homeFor } from "@/lib/home";

/**
 * Routes staff through the EXISTING SPA login (the shared LoginModal +
 * authAPI / Sanctum token).
 *
 * Where they land depends on the account: the office gets the portal
 * dashboard, a vessel's master or cook gets their own ship's stores. This is
 * the only login screen, so it serves both.
 */
export default function PortalLogin() {
  // The account, held between signing in and choosing a book. Where somebody
  // lands depends on what kind of account it is, and that is only known once
  // they have signed in — so it waits here rather than being fetched again.
  const [signedIn, setSignedIn] = useState(null);

  // Signed in, but no company chosen — either because they have only just
  // signed in, or because they arrived here from a refused request (a tab left
  // open while they switched company elsewhere). Either way the next step is
  // the same, so there is one path rather than two.
  const chosen = (() => {
    try { return localStorage.getItem("book"); } catch { return null; }
  })();

  if (isAuthenticated() && !chosen) {
    return (
      <BookChooser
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
        onLoginSuccess={(user) => setSignedIn(user)}
      />
    </div>
  );
}
