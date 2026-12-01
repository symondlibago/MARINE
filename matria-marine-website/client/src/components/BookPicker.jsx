import { useState } from 'react';
import { Building2, Check, Loader2 } from 'lucide-react';
import { authAPI } from '../pages/api';

/**
 * Which company's books to work in, chosen before either door is opened.
 *
 * Matria was re-registered: MATRIA MARINE SERVICES (S) PTE LTD trades from
 * 2027 under its own UEN, while the old company's orders carry on closing.
 * Both sets of books stay workable, and the Staff Portal and the Inventory
 * both read whichever is open — so the choice sits above them, not inside one.
 *
 * It lives here because this menu is where staff actually arrive after signing
 * in from the website. The portal's own login screen shows the same choice as
 * a full page; this is the same decision in the place people reach first.
 *
 * The chosen book rides on the access token, which the server issues — so
 * picking one here means asking for a new token, not setting a flag the
 * browser could set for itself.
 */

const BOOKS = [
  { key: 'v1', name: 'Matria Marine Services', detail: 'Up to 2026' },
  { key: 'v2', name: 'Matria Marine (S) Pte Ltd', detail: 'From 2027' },
];

export default function BookPicker() {
  const current = (() => {
    try { return localStorage.getItem('book'); } catch { return null; }
  })();

  const [chosen, setChosen] = useState(current);
  const [busy, setBusy] = useState(null);
  const [error, setError] = useState('');

  const choose = async (book) => {
    if (book === chosen) return;

    setBusy(book);
    setError('');

    try {
      await authAPI.chooseBook(book);
      setChosen(book);
    } catch (e) {
      setError(e?.response?.data?.message ?? 'Could not open those books.');
    } finally {
      setBusy(null);
    }
  };

  return (
    <div className="mb-3 rounded-lg border border-gray-200 bg-gray-50 p-3">
      <p className="mb-2 flex items-center gap-1.5 text-[11px] font-bold uppercase tracking-wide text-gray-500">
        <Building2 size={13} /> Working in
      </p>

      <div className="grid grid-cols-2 gap-2">
        {BOOKS.map((book) => {
          const active = chosen === book.key;

          return (
            <button
              key={book.key}
              onClick={() => choose(book.key)}
              disabled={!!busy}
              className={`rounded-lg border-2 p-2.5 text-left transition-colors disabled:opacity-60 ${
                active
                  ? 'border-[#28364b] bg-white'
                  : 'border-transparent bg-white hover:border-gray-300'
              }`}
            >
              <span className="flex items-start justify-between gap-1">
                <span className="font-raleway text-[11px] font-bold leading-tight text-[#28364b]">
                  {book.name}
                </span>
                {busy === book.key
                  ? <Loader2 size={13} className="shrink-0 animate-spin text-[#28364b]" />
                  : active && <Check size={13} className="shrink-0 text-[#28364b]" />}
              </span>
              <span className="mt-0.5 block text-[10px] text-gray-400">{book.detail}</span>
            </button>
          );
        })}
      </div>

      {!chosen && (
        <p className="mt-2 text-[11px] text-amber-700">
          Choose one before opening the portal or the inventory.
        </p>
      )}
      {error && <p className="mt-2 text-[11px] text-red-600">{error}</p>}
    </div>
  );
}
