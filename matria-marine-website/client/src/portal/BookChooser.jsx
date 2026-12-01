import { useState } from "react";
import { Building2, ArrowRight, Loader2 } from "lucide-react";
import { authAPI } from "@/pages/api";

/**
 * Which company are you working in?
 *
 * Shown straight after signing in, and again whenever the server says a book
 * has not been chosen. Matria was re-registered: the new company trades from
 * 2027 under its own UEN, and the old one's orders do not all close on the
 * 31st of December — so both sets of books stay open and somebody has to say
 * which one they are in.
 *
 * It is a whole screen rather than a dropdown in a corner on purpose. Picking
 * the wrong one means writing an invoice into the wrong company's accounts,
 * which is the kind of mistake that is found months later by an accountant.
 * Worth one deliberate click.
 */

const BOOKS = [
  {
    key: "v1",
    name: "Matria Marine Services",
    detail: "Everything traded up to the end of 2026",
    hint: "Open orders, unpaid invoices, past records",
    uen: "53500706W",
  },
  {
    key: "v2",
    name: "Matria Marine Services (S) Pte Ltd",
    detail: "Trading from 2027",
    hint: "New enquiries, orders and invoices",
    uen: "202649479R",
    fresh: true,
  },
];

export default function BookChooser({ onChosen, notice = "" }) {
  const [busy, setBusy] = useState(null);
  // `notice` carries a reason from the caller — a link naming a book this
  // account could not open, most likely — so the chooser explains why it is
  // being asked rather than appearing out of nowhere.
  const [error, setError] = useState(notice);

  const choose = async (book) => {
    setBusy(book);
    setError("");

    try {
      const response = await authAPI.chooseBook(book);
      onChosen?.(response.data.book);
    } catch (e) {
      setError(e?.response?.data?.message ?? "Could not open those books. Try again.");
      setBusy(null);
    }
  };

  return (
    <div className="flex min-h-screen items-center justify-center bg-slate-100 px-4 py-10">
      <div className="w-full max-w-3xl">
        <div className="mb-8 text-center">
          <img src="/logo.png" alt="Matria Marine" className="mx-auto mb-4 h-14 w-14 object-contain" />
          <h1 className="text-2xl font-bold text-[#28364b]">Which company are you working in?</h1>
          <p className="mt-2 text-sm text-slate-500">
            The two sets of books are kept separately. What you enter is recorded against the one you choose.
          </p>
        </div>

        <div className="grid gap-4 sm:grid-cols-2">
          {BOOKS.map((book) => (
            <button
              key={book.key}
              onClick={() => choose(book.key)}
              disabled={!!busy}
              className="group flex flex-col rounded-xl border-2 border-slate-200 bg-white p-6 text-left transition-all hover:border-[#28364b] hover:shadow-md disabled:cursor-not-allowed disabled:opacity-60"
            >
              <div className="flex items-start justify-between gap-3">
                <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-slate-50 ring-1 ring-slate-200">
                  <Building2 className="h-5 w-5 text-[#cebd88]" />
                </span>
                {book.fresh && (
                  <span className="rounded-full bg-[#cebd88]/25 px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide text-[#8a7a4a]">
                    New
                  </span>
                )}
              </div>

              <h2 className="mt-4 text-base font-bold leading-snug text-[#28364b]">{book.name}</h2>
              <p className="mt-1 text-sm text-slate-500">{book.detail}</p>

              <p className="mt-4 text-xs leading-relaxed text-slate-400">{book.hint}</p>

              <div className="mt-4 flex items-center justify-between border-t border-slate-100 pt-4">
                <span className="font-mono text-[11px] text-slate-400">UEN {book.uen}</span>
                {busy === book.key ? (
                  <Loader2 className="h-4 w-4 animate-spin text-[#28364b]" />
                ) : (
                  <ArrowRight className="h-4 w-4 text-slate-300 transition-colors group-hover:text-[#28364b]" />
                )}
              </div>
            </button>
          ))}
        </div>

        {error && <p className="mt-5 text-center text-sm text-amber-700">{error}</p>}

        <p className="mt-8 text-center text-xs text-slate-400">
          You can switch at any time — it signs you back in to the other set of books.
        </p>
      </div>
    </div>
  );
}
