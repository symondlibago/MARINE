import { Building2, ChevronsLeftRight } from "lucide-react";

/**
 * Which company's books are open, shown on every screen.
 *
 * Two sets of books behind one login, and the screens look identical in both —
 * so the only thing telling somebody which company they are about to invoice
 * is this. It is on the header rather than tucked in a menu for that reason.
 *
 * Switching goes back through the chooser, because the choice lives on the
 * access token: a new company means a new token, which means asking the server
 * for one. There is no client-side toggle, deliberately.
 */

const LABELS = {
  v1: { short: "Matria Marine Services", tone: "bg-slate-100 text-slate-600 ring-slate-200" },
  v2: { short: "Matria Marine (S) Pte Ltd", tone: "bg-[#cebd88]/25 text-[#8a7a4a] ring-[#cebd88]/40" },
};

/**
 * @param canSwitch  false for a ship's crew — they are shown which company
 *                   they are counting into, but changing it is not theirs to
 *                   do. A cook who landed in last year's books would see a
 *                   ship with different stock on it and no way to tell why.
 *                   Which company a vessel is being provisioned under is
 *                   decided ashore.
 */
export default function BookBadge({ canSwitch = true }) {
  const book = (() => {
    try { return localStorage.getItem("book"); } catch { return null; }
  })();

  // Nothing to show before a book has been chosen — the chooser is the only
  // screen that happens on, and it does not use this layout.
  if (!book || !LABELS[book]) return null;

  const { short, tone } = LABELS[book];

  const shared = `hidden items-center gap-1.5 rounded-full px-3 py-1 text-xs font-semibold ring-1 sm:inline-flex ${tone}`;

  if (!canSwitch) {
    return (
      <span title={`Working in ${short}`} className={shared}>
        <Building2 className="h-3.5 w-3.5" />
        {short}
      </span>
    );
  }

  const switchBooks = () => {
    try { localStorage.removeItem("book"); } catch { /* private window */ }
    window.location.assign("/portal/login");
  };

  return (
    <button
      onClick={switchBooks}
      title="Switch to the other company's books"
      className={`group ${shared} transition-colors hover:ring-2`}
    >
      <Building2 className="h-3.5 w-3.5" />
      {short}
      <ChevronsLeftRight className="h-3 w-3 opacity-50 transition-opacity group-hover:opacity-100" />
    </button>
  );
}
