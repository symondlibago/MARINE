<?php

namespace App\Http\Controllers;

use App\Support\Books;

use App\Mail\VendorQuoteRequest;
use App\Models\Award;
use App\Models\Offer;
use App\Models\PurchaseOrderItem;
use App\Models\SentLog;
use App\Support\DocNumber;
use App\Support\DocumentOrigin;
use App\Support\FxRates;
use App\Models\Quote;
use App\Models\QuoteAttachment;
use App\Models\QuoteItem;
use App\Models\Rfq;
use App\Models\RfqAttachment;
use App\Models\RfqItem;
use App\Models\RfqItemAttachment;
use App\Models\RfqVendor;
use App\Models\Vendor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class RfqController extends Controller
{
    /**
     * The enquiry list, split into work in progress and the closed archive.
     *
     * Closed enquiries only ever accumulate, and mixed in they bury the handful
     * anyone is actually working on. They are fetched separately rather than
     * filtered in the browser so the archive costs nothing until it is opened.
     */
    public function index(Request $request)
    {
        // Only an explicit open/closed filters. No parameter still means every
        // enquiry, because the dashboard counts them all and charts them by
        // status — narrowing the default would have quietly broken its totals.
        $tab = $request->query('tab');
        $tab = in_array($tab, ['open', 'closed'], true) ? $tab : null;

        $status = $request->query('status') ?: null;
        $term = trim((string) $request->query('q'));

        // Searching and filtering happen in SQL, not in the browser: the closed
        // archive only grows, and shipping all of it down to filter it there
        // gets slower every month.
        $narrow = function ($query) use ($status, $term) {
            $query
                ->when($status, fn ($q) => $q->where('status', $status))
                ->when($term !== '', fn ($q) => $q->where(function ($w) use ($term) {
                    $like = '%'.$term.'%';
                    $w->where('reference', 'like', $like)
                        ->orWhere('ship_name', 'like', $like)
                        ->orWhere('customer_reference', 'like', $like)
                        ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', $like));
                }));
        };

        $rfqs = Rfq::query()
            ->tap($narrow)
            // One operation's enquiries, or every one. Asking for nothing is
            // the portal's own view: the whole of what the company does.
            ->origin(DocumentOrigin::fromRequest($request))
            // The quotation carries the value of the job. Eager-loaded so the
            // list can show it on every row without a query per row.
            ->with([
                'customer:id,name',
                'offer:id,rfq_id,offer_number,currency,subtotal,markup_total,grand_total,status',
            ])
            ->withCount([
                'items',
                'rfqVendors',
                'quotes',
                // Vendors who have actually put a price on something.
                //
                // quotes_count cannot answer this: opening Compare & Award
                // back-fills an empty quote row for every vendor invited, so it
                // reads "all of them" the moment anyone looks at the grid. A
                // priced line is the real signal, and a cleared price deletes
                // its line, so this never counts a vendor who has withdrawn.
                'quotes as priced_quotes_count' => fn ($q) => $q->whereHas(
                    'items',
                    fn ($i) => $i->whereNotNull('unit_cost')
                ),
                // Vendors who sent a file back but have no price keyed in yet —
                // their quotation is sitting on the column waiting to be read.
                // Counted as one condition, not two totals compared: with one
                // vendor priced and a different one holding a file, comparing
                // the totals says nothing is outstanding when something is.
                'quotes as unpriced_files_count' => fn ($q) => $q
                    ->whereHas('attachments')
                    ->whereDoesntHave('items', fn ($i) => $i->whereNotNull('unit_cost')),
                // Lines with a vendor actually selected — closing an enquiry with
                // lines still unawarded is usually a slip, so the list can say so
                // before anything is locked.
                'items as awarded_items_count' => fn ($q) => $q->whereHas('awards'),
            ])
            ->when($tab, fn ($q) => $q->where('status', $tab === 'closed' ? '=' : '!=', 'closed'))
            ->orderByDesc('id')
            ->get();

        // Both tab totals in one grouped query, so switching tabs needs no
        // second round trip and neither count is ever stale against the other.
        // They carry the same search and status filter, so while you are
        // searching the tabs say how many matches are on the other side rather
        // than a total that has nothing to do with what is on screen.
        $byStatus = Rfq::query()
            ->tap($narrow)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');
        $closed = (int) ($byStatus['closed'] ?? 0);

        return response()->json([
            'success' => true,
            'data' => $rfqs,
            'meta' => ['open' => (int) $byStatus->sum() - $closed, 'closed' => $closed],
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateRfq($request);

        $rfq = DB::transaction(function () use ($data, $request) {
            $rfq = Rfq::create([
                'customer_id' => $data['customer_id'] ?? null,
                'customer_reference' => $data['customer_reference'] ?? null,
                'priority' => $data['priority'] ?? 'normal',
                'requirements' => $data['requirements'] ?? null,
                'ship_name' => $data['ship_name'] ?? null,
                'requested_by' => $data['requested_by'] ?? null,
                'delivery_port' => $data['delivery_port'] ?? null,
                'received_date' => $data['received_date'] ?? null,
                'base_currency' => strtoupper($data['base_currency']),
                'status' => 'draft',
                'notes' => $data['notes'] ?? null,
                'created_by' => $request->user()->id,
            ]);
            $rfq->reference = DocNumber::next('QTN'); // MMS-QTN-2026-00001 — reused by the customer Offer
            $rfq->save();

            $this->syncItems($rfq, $data['items'] ?? []);

            return $rfq;
        });

        return response()->json([
            'success' => true,
            'message' => 'Enquiry created.',
            'data' => $rfq->load('items'),
        ], 201);
    }

    public function show(Rfq $rfq)
    {
        $rfq->load([
            'customer:id,name,address,email',
            'items',
            'items.attachments:id,rfq_item_id,original_name,mime_type,size,created_at',
            'creator:id,name',
            'rfqVendors.vendor',
            'rfqVendors.items:id',
            'quotes.vendor',
            // Enquiry-wide files are internal only — no share flag to report.
            'attachments:id,rfq_id,original_name,size,created_at',
        ]);

        return response()->json(['success' => true, 'data' => $rfq]);
    }

    public function update(Request $request, Rfq $rfq)
    {
        $data = $this->validateRfq($request);

        // Every vendor quote holds an exchange rate INTO the enquiry's base
        // currency. Move the base and those rates are silently measuring the
        // wrong thing — a EUR quote left on a USD-era rate reads 16% high and
        // still says EUR. Remember the old base so they can be re-based below.
        $previousBase = strtoupper((string) $rfq->base_currency);
        $rateNotice = null;
        // Lines the user asked to remove that had to be kept, so the reply can
        // say so instead of letting them reappear unexplained.
        $keptQuoted = [];

        DB::transaction(function () use ($rfq, $data, &$keptQuoted) {
            $rfq->update([
                'customer_id' => $data['customer_id'] ?? null,
                'customer_reference' => $data['customer_reference'] ?? null,
                'priority' => $data['priority'] ?? 'normal',
                'requirements' => $data['requirements'] ?? null,
                'ship_name' => $data['ship_name'] ?? null,
                'requested_by' => $data['requested_by'] ?? null,
                'delivery_port' => $data['delivery_port'] ?? null,
                'received_date' => $data['received_date'] ?? null,
                'base_currency' => strtoupper($data['base_currency']),
                'notes' => $data['notes'] ?? null,
            ]);

            // Upsert line items: edit existing (matched by id), add new ones, and
            // remove omitted lines — but NEVER one a vendor has already quoted on.
            if (array_key_exists('items', $data)) {
                $keepIds = [];
                foreach (array_values($data['items']) as $i => $item) {
                    if (! empty($item['id']) && ($existing = $rfq->items()->whereKey($item['id'])->first())) {
                        $existing->update($this->itemAttributes($item, $i));
                        $keepIds[] = $existing->id;
                    } else {
                        $new = $rfq->items()->create($this->itemAttributes($item, $i));
                        $keepIds[] = $new->id;
                    }
                }

                $rfq->items()->whereNotIn('id', $keepIds)->with('attachments')->get()->each(function ($item) use (&$keptQuoted) {
                    // A line a vendor has already quoted on is kept: deleting it
                    // would destroy their price and orphan any award behind it.
                    //
                    // It used to be skipped in silence, so the line simply
                    // reappeared after saving with no reason given. Now it is
                    // named in the response — see $keptQuoted below.
                    if ($item->quoteItems()->count() > 0) {
                        $keptQuoted[] = $item->description;

                        return;
                    }
                    // The rows cascade, but the stored objects would not — clear
                    // the bucket first so a removed line leaves nothing behind.
                    foreach ($item->attachments as $file) {
                        Storage::disk($file->disk)->delete($file->path);
                    }
                    $item->delete();
                });
            }
        });

        $newBase = strtoupper((string) $rfq->fresh()->base_currency);

        if ($newBase !== $previousBase) {
            $rateNotice = $this->rebaseQuoteRates($rfq, $newBase);
        }

        $keptNotice = $keptQuoted ? sprintf(
            '%d line(s) could not be removed because a vendor has already quoted them: %s. '
            .'Remove the vendor\'s price first, or take the line off the quotation instead.',
            count($keptQuoted),
            collect($keptQuoted)->map(fn ($d) => '“'.Str::limit((string) $d, 40).'”')->implode(', ')
        ) : null;

        return response()->json([
            'success' => true,
            'message' => 'Enquiry updated.'
                .($rateNotice ? ' '.$rateNotice : '')
                .($keptNotice ? ' '.$keptNotice : ''),
            'kept_quoted_lines' => $keptQuoted,
            'data' => $rfq->load('items'),
        ]);
    }

    /**
     * Re-derive every vendor quote's exchange rate against a new base currency.
     *
     * A quote in the base currency is 1 by definition — no rate, no spread.
     * Anything else is re-read from the bank's board rate. If that cannot be
     * reached the old rate is left alone rather than replaced with a guess, and
     * the vendors needing a manual look are named in the returned notice.
     */
    private function rebaseQuoteRates(Rfq $rfq, string $newBase): ?string
    {
        $quotes = Quote::with('vendor:id,name')->where('rfq_id', $rfq->id)->get();

        if ($quotes->isEmpty()) {
            return null;
        }

        $stale = [];

        foreach ($quotes as $quote) {
            $currency = strtoupper((string) $quote->currency);

            if ($currency === $newBase) {
                if ((float) $quote->exchange_rate !== 1.0) {
                    $quote->update(['exchange_rate' => 1]);
                }

                continue;
            }

            $rate = FxRates::rateToBase($currency, $newBase);

            if ($rate === null) {
                $stale[] = $quote->vendor?->name ?: "vendor #{$quote->vendor_id}";

                continue;
            }

            $quote->update(['exchange_rate' => round($rate, 6)]);
        }

        if ($stale) {
            return 'Base currency changed to '.$newBase.', but no live rate was available for '
                .implode(', ', $stale).' — check their rate on Compare & Award before quoting.';
        }

        return 'Base currency changed to '.$newBase.'; vendor exchange rates were re-read.';
    }

    /** Reopen a locked enquiry so awards / quantities can be adjusted again. */
    public function reopen(Rfq $rfq)
    {
        if ($rfq->status === 'closed') {
            $rfq->update(['status' => 'awarded']);
        }

        return response()->json(['success' => true, 'message' => 'Enquiry reopened for editing.']);
    }

    public function destroy(Rfq $rfq)
    {
        $rfq->delete();

        return response()->json(['success' => true, 'message' => 'Enquiry deleted.']);
    }

    /**
     * Select vendors and "send to all" — create a unique magic link per vendor
     * and email it. Sent synchronously (no queue worker).
     */
    public function send(Request $request, Rfq $rfq)
    {
        $data = $request->validate([
            'vendor_ids' => ['required', 'array', 'min:1'],
            'vendor_ids.*' => ['integer', 'exists:vendors,id'],
            // Optional subset of line items to ask these vendors for (e.g. only
            // the food lines for a food supplier). Omit = ask for everything.
            'item_ids' => ['sometimes', 'array'],
            'item_ids.*' => ['integer'],
            'subject' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'string', 'max:5000'],
        ]);

        $staff = $request->user();
        $results = [];

        foreach ($data['vendor_ids'] as $vendorId) {
            $vendor = Vendor::find($vendorId);

            $rv = RfqVendor::firstOrNew(['rfq_id' => $rfq->id, 'vendor_id' => $vendorId]);
            if (! $rv->token) {
                $rv->token = Str::random(48);
            }
            if (! $rv->seq) {
                // Per-enquiry vendor index → the RFQ-number suffix (-01, -02…).
                $rv->seq = (int) RfqVendor::where('rfq_id', $rfq->id)->max('seq') + 1;
            }
            $rv->status = 'requested';
            $rv->channel = 'email';
            $rv->sent_at = now();
            $rv->save();

            $this->syncVendorItems($rv, $rfq, $data['item_ids'] ?? null);

            $emails = \App\Support\Recipients::emails($vendor->email);
            if (! $emails) {
                $results[] = ['vendor_id' => $vendorId, 'vendor' => $vendor->name, 'sent' => false, 'error' => 'No valid email on file'];

                continue;
            }
            $to = implode(', ', $emails);

            $link = rtrim(config('procurement.frontend_url'), '/').'/quote/'.$rv->token;

            try {
                Mail::to($emails)->bcc(config('mail.from.address'))->send(
                    new VendorQuoteRequest($rfq, $vendor, $link, $data['message'] ?? null, $data['subject'] ?? null, $staff)
                );
                $results[] = ['vendor_id' => $vendorId, 'vendor' => $vendor->name, 'email' => $to, 'sent' => true];
                SentLog::record([
                    'type' => 'RFQ', 'reference' => $rfq->reference,
                    'recipient_name' => $vendor->name, 'recipient_email' => $to,
                    'subject' => $data['subject'] ?? ('Request for Quotation — '.$rfq->reference),
                    'status' => 'sent', 'sent_by' => $staff?->id, 'sent_by_name' => $staff?->name,
                ]);
            } catch (\Throwable $e) {
                $results[] = ['vendor_id' => $vendorId, 'vendor' => $vendor->name, 'email' => $to, 'sent' => false, 'error' => $e->getMessage()];
                SentLog::record([
                    'type' => 'RFQ', 'reference' => $rfq->reference,
                    'recipient_name' => $vendor->name, 'recipient_email' => $to,
                    'subject' => $data['subject'] ?? ('Request for Quotation — '.$rfq->reference),
                    'status' => 'failed', 'error' => $e->getMessage(), 'sent_by' => $staff?->id, 'sent_by_name' => $staff?->name,
                ]);
            }
        }

        if ($rfq->status === 'draft') {
            $rfq->update(['status' => 'sent']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Send processed.',
            'data' => ['results' => $results],
        ]);
    }

    /**
     * Add vendors to the enquiry as EXTERNAL sources — no email is sent. Use when the
     * vendors were contacted outside the app; staff key their prices in Compare & Award.
     * Only registers the vendor so they become an awardable column.
     */
    public function sendExternal(Request $request, Rfq $rfq)
    {
        $data = $request->validate([
            'vendor_ids' => ['required', 'array', 'min:1'],
            'vendor_ids.*' => ['integer', 'exists:vendors,id'],
            'item_ids' => ['sometimes', 'array'],
            'item_ids.*' => ['integer'],
        ]);

        $added = [];
        foreach ($data['vendor_ids'] as $vendorId) {
            $vendor = Vendor::find($vendorId);
            $rv = RfqVendor::firstOrNew(['rfq_id' => $rfq->id, 'vendor_id' => $vendorId]);
            if (! $rv->token) {
                $rv->token = Str::random(48);
            }
            if (! $rv->seq) {
                $rv->seq = (int) RfqVendor::where('rfq_id', $rfq->id)->max('seq') + 1;
            }
            // Don't downgrade a vendor that was already emailed.
            if (! $rv->exists || ! $rv->sent_at) {
                $rv->channel = 'external';
                $rv->status = $rv->status ?: 'requested';
            }
            $rv->save();

            $this->syncVendorItems($rv, $rfq, $data['item_ids'] ?? null);

            $added[] = ['vendor_id' => $vendorId, 'vendor' => $vendor?->name];
        }

        if ($rfq->status === 'draft') {
            $rfq->update(['status' => 'sent']);
        }

        return response()->json([
            'success' => true,
            'message' => count($added).' vendor(s) added as external — no email sent.',
            'data' => ['results' => $added],
        ]);
    }

    /**
     * Comparison grid: rows = line items, columns = vendors who quoted,
     * each cell = unit cost converted to the enquiry base currency.
     */
    public function compare(Rfq $rfq)
    {
        // Vendors only get a Quote row when they submit through the link. In
        // practice many vendors ignore the link and just email their quotation,
        // so back-fill an empty quote for every vendor the RFQ was sent to —
        // that way each shows as a column staff can key the price + remark into.
        $rfq->loadMissing(['rfqVendors', 'quotes']);
        $quotedVendorIds = $rfq->quotes->pluck('vendor_id')->all();
        foreach ($rfq->rfqVendors as $rv) {
            if (! in_array($rv->vendor_id, $quotedVendorIds, true)) {
                Quote::firstOrCreate(
                    ['rfq_id' => $rfq->id, 'vendor_id' => $rv->vendor_id],
                    ['currency' => $rfq->base_currency, 'exchange_rate' => 1, 'status' => 'draft']
                );
            }
        }

        // A quote priced in the enquiry's own currency converts at 1, always.
        // Anything else is a rate left over from a base currency this enquiry
        // no longer uses, which reads as an inflated price still labelled with
        // the new currency. Correct it in place rather than showing it wrong.
        Quote::where('rfq_id', $rfq->id)
            ->where('currency', $rfq->base_currency)
            ->where('exchange_rate', '!=', 1)
            ->update(['exchange_rate' => 1]);

        $rfq->load(['items.awards', 'quotes.vendor', 'quotes.items', 'quotes.attachments', 'rfqVendors.items:id']);

        $quotes = $rfq->quotes;
        $itemCount = $rfq->items->count();

        // Which items each vendor was asked for. null = asked for all of them.
        $askedMap = [];
        foreach ($rfq->rfqVendors as $rv) {
            $ids = $rv->items->pluck('id')->all();
            $askedMap[$rv->vendor_id] = count($ids) ? $ids : null;
        }
        $isAsked = fn ($vendorId, $itemId) => ($askedMap[$vendorId] ?? null) === null
            || in_array($itemId, $askedMap[$vendorId], true);

        // Per vendor: their total quote value (base currency) and whether they
        // priced every line (complete) or left some un-quoted (incomplete).
        $vendors = $quotes->map(function (Quote $q) use ($rfq, $itemCount, $askedMap, $isAsked) {
            $quoted = 0;
            $total = 0.0;
            // Completeness is measured against what this vendor was asked for.
            $askedCount = ($askedMap[$q->vendor_id] ?? null) === null ? $itemCount : count($askedMap[$q->vendor_id]);
            foreach ($rfq->items as $item) {
                if (! $isAsked($q->vendor_id, $item->id)) {
                    continue;
                }
                $qi = $q->items->firstWhere('rfq_item_id', $item->id);
                if ($qi && $qi->unit_cost !== null) {
                    $quoted++;
                    $total += (float) $qi->unit_cost * (float) $q->exchange_rate * (float) $item->qty;
                }
            }

            return [
                'vendor_id' => $q->vendor_id,
                'vendor_name' => $q->vendor->name,
                'quote_id' => $q->id,
                'quotation_number' => $q->quotation_number,
                'currency' => $q->currency,
                'exchange_rate' => (float) $q->exchange_rate,
                'total_base' => round($total, 2),
                'quoted_count' => $quoted,
                'item_count' => $askedCount,
                'complete' => $askedCount > 0 && $quoted === $askedCount,
                // Both the vendor's own uploads and the ones staff filed for them.
                // Staff never see less than the vendor does; the vendor sees less.
                'attachments' => $q->attachments->map(fn ($a) => [
                    'id' => $a->id,
                    'name' => $a->original_name,
                    'size' => $a->size,
                    'internal' => $a->isInternal(),
                ])->values(),
            ];
        })->values();

        $rows = $rfq->items->map(function ($item) use ($quotes, $isAsked) {
            $cells = $quotes->map(function (Quote $quote) use ($item, $isAsked) {
                // Vendor wasn't sent this line — show it as not applicable.
                if (! $isAsked($quote->vendor_id, $item->id)) {
                    return ['vendor_id' => $quote->vendor_id, 'quoted' => false, 'asked' => false];
                }
                $qi = $quote->items->firstWhere('rfq_item_id', $item->id);
                if (! $qi) {
                    return ['vendor_id' => $quote->vendor_id, 'quoted' => false, 'asked' => true];
                }

                $baseCost = (float) $qi->unit_cost * (float) $quote->exchange_rate;

                return [
                    'vendor_id' => $quote->vendor_id,
                    'quote_id' => $quote->id,
                    'quote_item_id' => $qi->id,
                    'quoted' => true,
                    'asked' => true,
                    'unit_cost' => (float) $qi->unit_cost,
                    'currency' => $quote->currency,
                    'base_cost' => round($baseCost, 4),
                    'remarks' => $qi->remarks,
                ];
            })->values();

            $lowest = $cells->where('quoted', true)->min('base_cost');

            return [
                'rfq_item_id' => $item->id,
                'description' => $item->description,
                'impa_no' => $item->impa_no,
                'accounting_code' => $item->accounting_code,
                'qty' => (float) $item->qty,
                'unit' => $item->unit,
                'lowest_base_cost' => $lowest,
                // A line can be split across vendors, so awards is a list.
                // 'award' stays for the single-vendor case older clients read.
                'awards' => $item->awards->map(fn ($a) => [
                    'vendor_id' => (int) $a->vendor_id,
                    'qty_to_buy' => (float) $a->qty_to_buy,
                    'unit_cost' => (float) $a->unit_cost,
                ])->values(),
                'award' => $item->awards->first() ? [
                    'vendor_id' => $item->awards->first()->vendor_id,
                    'qty_to_buy' => (float) $item->awards->first()->qty_to_buy,
                    'unit_cost' => (float) $item->awards->first()->unit_cost,
                ] : null,
                'cells' => $cells,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => [
                'rfq' => [
                    'id' => $rfq->id,
                    'reference' => $rfq->reference,
                    'ship_name' => $rfq->ship_name,
                    'base_currency' => $rfq->base_currency,
                    'status' => $rfq->status,
                ],
                'vendors' => $vendors,
                'rows' => $rows,
            ],
        ]);
    }

    /** Update a quote's currency and/or exchange rate (staff normalising in the grid). */
    public function updateQuoteRate(Request $request, Quote $quote)
    {
        $data = $request->validate([
            'exchange_rate' => ['sometimes', 'numeric', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'quotation_number' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        $update = [];
        if (array_key_exists('exchange_rate', $data)) {
            $update['exchange_rate'] = $data['exchange_rate'];
        }
        if (array_key_exists('currency', $data)) {
            $update['currency'] = strtoupper($data['currency']);
        }
        if (array_key_exists('quotation_number', $data)) {
            // Staff key in the vendor's quote/reference number (for vendors who emailed it).
            $update['quotation_number'] = $data['quotation_number'] ?: null;
        }
        if ($update) {
            $quote->update($update);
        }

        return response()->json(['success' => true, 'data' => $quote]);
    }

    /**
     * Staff key in (or clear) a vendor's unit prices on the compare grid — used
     * when a vendor only uploaded a file and left the price fields blank.
     */
    public function saveVendorPrices(Request $request, Quote $quote)
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.rfq_item_id' => ['required', 'integer'],
            'items.*.unit_cost' => ['nullable', 'numeric', 'min:0'],
            'items.*.remarks' => ['nullable', 'string', 'max:1000'],
        ]);

        $validIds = RfqItem::where('rfq_id', $quote->rfq_id)->pluck('id');

        foreach ($data['items'] as $row) {
            if (! $validIds->contains($row['rfq_item_id'])) {
                continue;
            }
            $cost = $row['unit_cost'] ?? null;
            if ($cost === null || $cost === '') {
                // Cleared price → drop the line.
                QuoteItem::where('quote_id', $quote->id)->where('rfq_item_id', $row['rfq_item_id'])->delete();

                continue;
            }
            QuoteItem::updateOrCreate(
                ['quote_id' => $quote->id, 'rfq_item_id' => $row['rfq_item_id']],
                ['unit_cost' => $cost, 'remarks' => $row['remarks'] ?? null]
            );
        }

        return response()->json(['success' => true, 'message' => 'Prices saved.']);
    }

    /**
     * Correct a vendor's submitted quotation in one atomic edit.
     *
     * Vendors routinely phone in to say they mis-keyed something. Two different
     * kinds of field live side by side on that screen, and the distinction
     * matters:
     *
     *   - unit cost, remarks, currency, rate, quotation no. belong to THIS
     *     vendor's quote and touch nobody else;
     *   - description and qty belong to the enquiry line, so editing them
     *     rewrites what every other vendor was asked for.
     *
     * Both are allowed (a vendor spotting a typo in our own enquiry is the
     * usual reason for the call) but the enquiry-wide ones are reported back so
     * the UI can say plainly what just happened.
     *
     * Everything runs in one transaction: a correction never half-applies.
     */
    public function updateVendorQuote(Request $request, Rfq $rfq, Vendor $vendor)
    {
        // A closed enquiry is a finished record — same rule as Compare & Award.
        if ($rfq->status === 'closed') {
            return response()->json([
                'success' => false,
                'message' => 'This enquiry is locked. Reopen it before editing a vendor quotation.',
            ], 422);
        }

        $quote = Quote::where('rfq_id', $rfq->id)->where('vendor_id', $vendor->id)->first();

        if (! $quote) {
            return response()->json(['success' => false, 'message' => 'This vendor has no quotation on this enquiry.'], 404);
        }

        $data = $request->validate([
            'currency' => ['sometimes', 'string', 'size:3'],
            'exchange_rate' => ['sometimes', 'numeric', 'gt:0'],
            'quotation_number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'items' => ['sometimes', 'array'],
            'items.*.rfq_item_id' => ['required', 'integer'],
            'items.*.description' => ['sometimes', 'required', 'string', 'max:8000'],
            'items.*.impa_no' => ['sometimes', 'nullable', 'string', 'max:60'],
            'items.*.accounting_code' => ['sometimes', 'nullable', 'string', 'max:100'],
            'items.*.qty' => ['sometimes', 'required', 'numeric', 'gt:0'],
            'items.*.unit' => ['sometimes', 'nullable', 'string', 'max:50'],
            'items.*.unit_cost' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'items.*.remarks' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ]);

        // Only lines that belong to this enquiry, keyed for O(1) lookup.
        $lines = $rfq->items()->with('awards')->get()->keyBy('id');

        // Reject the whole edit up-front if any line would end up with less
        // quantity than is already awarded on it. Better to refuse than to
        // leave awards pointing at a quantity that no longer exists.
        foreach ($data['items'] ?? [] as $row) {
            $line = $lines->get($row['rfq_item_id']);
            if (! $line || ! array_key_exists('qty', $row)) {
                continue;
            }

            $awarded = $line->awardedQty();
            $newQty = (float) $row['qty'];

            // One vendor taking the entire line is unambiguous — that award
            // simply follows the new quantity. Anything else (a split, or a
            // part-awarded line) needs a human to re-decide the shares.
            $wholeLineToOneVendor = $line->awards->count() === 1
                && abs($awarded - (float) $line->qty) < 0.0001;

            if ($newQty < $awarded && ! $wholeLineToOneVendor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Line "'.Str::limit($line->description, 40).'" already has '
                        .rtrim(rtrim(number_format($awarded, 3, '.', ''), '0'), '.')
                        .' awarded across vendors, so the quantity cannot drop to '
                        .rtrim(rtrim(number_format($newQty, 3, '.', ''), '0'), '.')
                        .'. Un-award it on Compare & Award first.',
                ], 422);
            }
        }

        $enquiryWide = [];      // changes other vendors will also see
        $notes = [];            // things staff should know but that don't block
        $pricesChanged = false; // drives the "an offer already exists" warning

        DB::transaction(function () use ($data, $rfq, $quote, $vendor, $lines, &$enquiryWide, &$notes, &$pricesChanged) {
            // --- Quote header (this vendor only) ---
            $header = [];
            if (array_key_exists('currency', $data)) {
                $header['currency'] = strtoupper($data['currency']);
            }
            if (array_key_exists('exchange_rate', $data)) {
                $header['exchange_rate'] = $data['exchange_rate'];
            }
            if (array_key_exists('quotation_number', $data)) {
                $header['quotation_number'] = $data['quotation_number'] ?: null;
            }
            // Quoting in the enquiry's own currency can only ever be 1:1.
            if (($header['currency'] ?? $quote->currency) === $rfq->base_currency) {
                $header['exchange_rate'] = 1;
            }
            if ($header) {
                $quote->update($header);
            }

            foreach ($data['items'] ?? [] as $row) {
                $line = $lines->get($row['rfq_item_id']);
                if (! $line) {
                    continue; // not part of this enquiry — ignore rather than trust
                }

                // --- Enquiry line (every vendor sees this) ---
                $lineChanges = [];
                if (array_key_exists('description', $row) && $row['description'] !== $line->description) {
                    $lineChanges['description'] = $row['description'];
                }
                if (array_key_exists('unit', $row) && ($row['unit'] ?: null) !== $line->unit) {
                    $lineChanges['unit'] = $row['unit'] ?: null;
                }
                foreach (['impa_no', 'accounting_code'] as $ref) {
                    if (array_key_exists($ref, $row) && ($row[$ref] ?: null) !== $line->$ref) {
                        $lineChanges[$ref] = $row[$ref] ?: null;
                    }
                }
                if (array_key_exists('qty', $row) && abs((float) $row['qty'] - (float) $line->qty) > 0.0001) {
                    $lineChanges['qty'] = $row['qty'];
                }

                if ($lineChanges) {
                    $oldQty = (float) $line->qty;
                    $line->update($lineChanges);
                    $enquiryWide[] = Str::limit($line->description, 40);

                    // Sole vendor holding the whole line: keep their award in
                    // step with the new quantity (guarded above).
                    if (array_key_exists('qty', $lineChanges) && $line->awards->count() === 1) {
                        $award = $line->awards->first();
                        if (abs((float) $award->qty_to_buy - $oldQty) < 0.0001) {
                            $award->update(['qty_to_buy' => $lineChanges['qty']]);
                        }
                    }
                }

                // --- This vendor's price and remark ---
                if (! array_key_exists('unit_cost', $row) && ! array_key_exists('remarks', $row)) {
                    continue;
                }

                $existing = QuoteItem::where('quote_id', $quote->id)
                    ->where('rfq_item_id', $line->id)
                    ->first();

                $cost = $row['unit_cost'] ?? null;

                // Clearing the price means "this vendor did not quote this line".
                if (array_key_exists('unit_cost', $row) && ($cost === null || $cost === '')) {
                    if ($existing) {
                        $blocker = Award::where('rfq_item_id', $line->id)->where('vendor_id', $vendor->id)->exists();
                        if ($blocker) {
                            $notes[] = 'Kept the price on "'.Str::limit($line->description, 30)
                                .'" — it is awarded to this vendor. Un-award it first to clear the price.';

                            continue;
                        }
                        $existing->delete();
                    }

                    continue;
                }

                $attrs = [];
                if (array_key_exists('unit_cost', $row)) {
                    $attrs['unit_cost'] = $cost;
                }
                if (array_key_exists('remarks', $row)) {
                    $attrs['remarks'] = $row['remarks'] ?: null;
                }

                $before = $existing ? (float) $existing->unit_cost : null;

                $quoteItem = QuoteItem::updateOrCreate(
                    ['quote_id' => $quote->id, 'rfq_item_id' => $line->id],
                    $attrs
                );

                if (array_key_exists('unit_cost', $attrs) && ($before === null || abs($before - (float) $cost) > 0.00001)) {
                    $pricesChanged = true;
                }

                // An award snapshots the price it was won at, and the customer
                // offer prices off that snapshot — so a corrected price has to
                // reach the award too, or the customer is quoted the old figure.
                if (! array_key_exists('unit_cost', $attrs)) {
                    continue;
                }

                $award = Award::where('rfq_item_id', $line->id)->where('vendor_id', $vendor->id)->first();
                if (! $award || abs((float) $award->unit_cost - (float) $cost) < 0.00001) {
                    continue;
                }

                // A purchase order is an issued document — never rewrite one
                // from here; flag it so staff can amend the PO deliberately.
                if (PurchaseOrderItem::where('award_id', $award->id)->exists()) {
                    $notes[] = 'A purchase order already covers "'.Str::limit($line->description, 30)
                        .'" at '.number_format((float) $award->unit_cost, 2).' — update that PO separately.';

                    continue;
                }

                $award->update(['unit_cost' => $cost, 'quote_item_id' => $quoteItem->id]);
                $notes[] = 'Award on "'.Str::limit($line->description, 30).'" repriced to '.number_format((float) $cost, 2).'.';
            }
        });

        // A customer offer stores the price it was built with, so correcting a
        // cost afterwards leaves the customer looking at the old figure.
        if ($pricesChanged && Offer::where('rfq_id', $rfq->id)->exists()) {
            $notes[] = 'A customer offer already exists for this enquiry and was priced before this change — re-check its markup.';
        }

        $message = 'Quotation updated.';
        if ($enquiryWide) {
            $message .= ' '.count($enquiryWide).' enquiry line(s) changed for every vendor: '
                .implode('; ', array_unique($enquiryWide)).'.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => ['notes' => $notes],
        ]);
    }

    /**
     * Staff upload the customer's original enquiry files (PDF / Word / Excel).
     * Internal only — these are never exposed on the public vendor or customer
     * endpoints, so only logged-in staff can ever see them.
     */
    public function uploadAttachments(Request $request, Rfq $rfq)
    {
        $request->validate([
            'files' => ['required', 'array', 'max:10'],
            'files.*' => ['file', 'max:10240', 'mimes:pdf,doc,docx,xls,xlsx,jpg,jpeg,png,webp'],
        ]);

        foreach ($request->file('files') as $file) {
            $path = $file->store(Books::path('rfqs/'.$rfq->id), 'r2');
            $rfq->attachments()->create([
                'disk' => 'r2',
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
                'size' => $file->getSize(),
                'uploaded_by' => $request->user()?->id,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'File(s) uploaded.',
            'data' => $this->attachmentList($rfq),
        ]);
    }

    /**
     * Attach files to ONE enquiry line — the photo, drawing or spec sheet for
     * that part. These are vendor-facing: a vendor asked to quote the line
     * receives them with the enquiry email, with no separate flag to set.
     */
    public function uploadItemAttachments(Request $request, Rfq $rfq, RfqItem $item)
    {
        abort_unless($item->rfq_id === $rfq->id, 404);

        $request->validate([
            'files' => ['required', 'array', 'max:10'],
            'files.*' => ['file', 'max:10240', 'mimes:pdf,doc,docx,xls,xlsx,jpg,jpeg,png,webp'],
        ]);

        foreach ($request->file('files') as $file) {
            $path = $file->store(Books::path('rfqs/'.$rfq->id.'/items/'.$item->id), 'r2');
            $item->attachments()->create([
                'disk' => 'r2',
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
                'size' => $file->getSize(),
                'uploaded_by' => $request->user()?->id,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'File(s) attached to the line.',
            'data' => $this->itemAttachmentList($item),
        ]);
    }

    public function deleteItemAttachment(Rfq $rfq, RfqItem $item, RfqItemAttachment $attachment)
    {
        abort_unless($item->rfq_id === $rfq->id && $attachment->rfq_item_id === $item->id, 404);

        Storage::disk($attachment->disk)->delete($attachment->path);
        $attachment->delete();

        return response()->json([
            'success' => true,
            'message' => 'File removed from the line.',
            'data' => $this->itemAttachmentList($item),
        ]);
    }

    public function itemAttachmentUrl(Rfq $rfq, RfqItem $item, RfqItemAttachment $attachment)
    {
        abort_unless($item->rfq_id === $rfq->id && $attachment->rfq_item_id === $item->id, 404);

        $url = Storage::disk($attachment->disk)->temporaryUrl($attachment->path, now()->addMinutes(10));

        return response()->json(['success' => true, 'data' => ['url' => $url, 'name' => $attachment->original_name]]);
    }

    private function itemAttachmentList(RfqItem $item)
    {
        return $item->attachments()->get(['id', 'rfq_item_id', 'original_name', 'mime_type', 'size', 'created_at']);
    }

    private function attachmentList(Rfq $rfq)
    {
        return $rfq->attachments()->get(['id', 'rfq_id', 'original_name', 'size', 'created_at']);
    }

    /** Short-lived signed URL so staff can open a customer file (R2 is private). */
    public function rfqAttachmentUrl(Rfq $rfq, RfqAttachment $attachment)
    {
        abort_unless($attachment->rfq_id === $rfq->id, 404);

        $url = Storage::disk($attachment->disk)->temporaryUrl($attachment->path, now()->addMinutes(10));

        return response()->json(['success' => true, 'data' => ['url' => $url, 'name' => $attachment->original_name]]);
    }

    public function deleteAttachment(Rfq $rfq, RfqAttachment $attachment)
    {
        abort_unless($attachment->rfq_id === $rfq->id, 404);

        Storage::disk($attachment->disk)->delete($attachment->path);
        $attachment->delete();

        return response()->json([
            'success' => true,
            'message' => 'File removed.',
            'data' => $rfq->attachments()->get(['id', 'rfq_id', 'original_name', 'size', 'created_at']),
        ]);
    }

    /** Short-lived signed URL so staff can open a vendor's uploaded file (R2 is private). */
    public function attachmentUrl(Quote $quote, QuoteAttachment $attachment)
    {
        abort_unless($attachment->quote_id === $quote->id, 404);

        $url = Storage::disk($attachment->disk)->temporaryUrl($attachment->path, now()->addMinutes(10));

        return response()->json(['success' => true, 'data' => ['url' => $url, 'name' => $attachment->original_name]]);
    }

    /**
     * Staff file a vendor's own quotation themselves — the PDF, Word or Excel a
     * vendor emailed back instead of using their quote link. It lands in that
     * vendor's column on Compare & Award, beside anything they uploaded.
     *
     * Internal only, twice over: it is stored under the staff folder so the
     * vendor's own link neither lists nor can delete it, and quote attachments
     * are read back through this controller alone — no customer offer, PDF or
     * email ever carries one.
     */
    public function uploadQuoteAttachments(Request $request, Quote $quote)
    {
        $request->validate([
            'files' => ['required', 'array', 'max:10'],
            'files.*' => ['file', 'max:10240', 'mimes:pdf,doc,docx,xls,xlsx,csv,txt,jpg,jpeg,png,webp'],
        ]);

        foreach ($request->file('files') as $file) {
            $path = $file->store(Books::path(QuoteAttachment::staffPathFor($quote->id)), 'r2');
            $quote->attachments()->create([
                'disk' => 'r2',
                'path' => $path,
                'original_name' => $file->getClientOriginalName(),
                'mime_type' => $file->getClientMimeType(),
                'size' => $file->getSize(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'File(s) attached to the vendor quote.',
            'data' => $this->quoteAttachmentList($quote),
        ]);
    }

    /** Staff remove a file from a vendor's quote — their upload or ours. */
    public function deleteQuoteAttachment(Quote $quote, QuoteAttachment $attachment)
    {
        abort_unless($attachment->quote_id === $quote->id, 404);

        Storage::disk($attachment->disk)->delete($attachment->path);
        $attachment->delete();

        return response()->json([
            'success' => true,
            'message' => 'File removed.',
            'data' => $this->quoteAttachmentList($quote),
        ]);
    }

    private function quoteAttachmentList(Quote $quote): array
    {
        return $quote->attachments()->get()
            ->map(fn ($a) => [
                'id' => $a->id,
                'name' => $a->original_name,
                'size' => $a->size,
                'internal' => $a->isInternal(),
            ])
            ->values()
            ->all();
    }

    /** Save the awarded vendor + qty per line item. */
    public function saveAwards(Request $request, Rfq $rfq)
    {
        $data = $request->validate([
            // 'present' (not 'required') so an empty list is valid — staff can
            // un-award everything and save to undo accidental clicks.
            'awards' => ['present', 'array'],
            'awards.*.rfq_item_id' => ['required', 'integer'],
            'awards.*.vendor_id' => ['required', 'integer'],
            'awards.*.quote_item_id' => ['nullable', 'integer'],
            'awards.*.qty_to_buy' => ['required', 'numeric', 'min:0'],
            'awards.*.unit_cost' => ['required', 'numeric', 'min:0'],
        ]);

        $itemIds = $rfq->items()->pluck('id');

        DB::transaction(function () use ($data, $rfq, $itemIds) {
            $keptItemIds = [];
            $keptAwardIds = [];
            foreach ($data['awards'] as $a) {
                if (! $itemIds->contains($a['rfq_item_id'])) {
                    continue;
                }
                // Keyed on line AND vendor: one line can now be split across
                // several vendors, each with its own quantity.
                $award = Award::updateOrCreate(
                    ['rfq_item_id' => $a['rfq_item_id'], 'vendor_id' => $a['vendor_id']],
                    [
                        'quote_item_id' => $a['quote_item_id'] ?? null,
                        'qty_to_buy' => $a['qty_to_buy'],
                        'unit_cost' => $a['unit_cost'],
                    ]
                );
                $keptItemIds[] = (int) $a['rfq_item_id'];
                $keptAwardIds[] = $award->id;
            }

            // The grid posts the FULL award state, so any line/vendor pairing
            // missing from the payload was un-awarded on screen — drop it.
            Award::whereIn('rfq_item_id', $itemIds)
                ->whereNotIn('id', $keptAwardIds)
                ->delete();

            $offer = Offer::where('rfq_id', $rfq->id)->first();
            if ($offer) {
                foreach ($data['awards'] as $a) {
                    if (! $itemIds->contains($a['rfq_item_id'])) {
                        continue;
                    }
                    $qi = ($a['quote_item_id'] ?? null) ? QuoteItem::find($a['quote_item_id']) : null;
                    $remark = $qi?->remarks;
                    if ($remark !== null && $remark !== '') {
                        $offer->items()->where('rfq_item_id', $a['rfq_item_id'])->update(['remarks' => $remark]);
                    }
                }
            }

            if ($rfq->status !== 'closed') {
                // No awards left after this save → drop back to "quoting".
                $rfq->update(['status' => count($keptItemIds) ? 'awarded' : 'quoting']);
            }
        });

        return response()->json(['success' => true, 'message' => 'Awards saved.']);
    }

    /** Lock the enquiry: mark winning vendors selected, status -> closed. */
    public function finish(Rfq $rfq)
    {
        $rfq->load('items.awards');

        DB::transaction(function () use ($rfq) {
            // A split line has a winning vendor per portion — collect them all.
            $awardedVendorIds = $rfq->items
                ->flatMap(fn ($i) => $i->awards->pluck('vendor_id'))
                ->filter()
                ->unique()
                ->values();

            RfqVendor::where('rfq_id', $rfq->id)
                ->whereIn('vendor_id', $awardedVendorIds)
                ->update(['status' => 'selected']);

            $rfq->update(['status' => 'closed']);
        });

        return response()->json(['success' => true, 'message' => 'Enquiry finished and locked.']);
    }

    /** Distinct line-item descriptions used on previous enquiries (autocomplete). */
    public function itemSuggestions(Request $request)
    {
        $q = $request->query('q');

        $descriptions = RfqItem::query()
            ->when($q, fn ($query) => $query->where('description', 'like', "%{$q}%"))
            ->distinct()
            ->orderBy('description')
            ->limit(20)
            ->pluck('description');

        return response()->json(['success' => true, 'data' => $descriptions]);
    }

    private function validateRfq(Request $request): array
    {
        return $request->validate([
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer_reference' => ['nullable', 'string', 'max:255'],
            'priority' => ['nullable', 'string', 'in:low,normal,high,urgent'],
            'requirements' => ['nullable', 'array'],
            'requirements.*' => ['string', 'max:255'],
            'ship_name' => ['nullable', 'string', 'max:255'],
            'requested_by' => ['nullable', 'string', 'max:255'],
            'delivery_port' => ['nullable', 'string', 'max:255'],
            'received_date' => ['nullable', 'date'],
            'base_currency' => ['required', 'string', 'size:3'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['sometimes', 'array'],
            'items.*.id' => ['nullable', 'integer'],
            // Long spec text is normal on marine line items; the column is TEXT.
            'items.*.description' => ['required', 'string', 'max:8000'],
            // IMPA / ISSA / maker part no. — free text, shown to vendors.
            'items.*.impa_no' => ['nullable', 'string', 'max:60'],
            // Internal cost coding, mixed letters and digits. Never sent out.
            'items.*.accounting_code' => ['nullable', 'string', 'max:100'],
            'items.*.qty' => ['required', 'numeric', 'min:0'],
            'items.*.unit' => ['nullable', 'string', 'max:50'],
        ]);
    }

    /** The line fields that come straight off the form, in one place. */
    private function itemAttributes(array $item, int $sort): array
    {
        return [
            'description' => $item['description'],
            'impa_no' => $item['impa_no'] ?? null,
            'accounting_code' => $item['accounting_code'] ?? null,
            'qty' => $item['qty'],
            'unit' => $item['unit'] ?? null,
            'sort' => $sort,
        ];
    }

    /**
     * Record which line items a vendor was asked to quote on. Storing NO rows
     * means "all items" — so if the selection is empty or covers every line, we
     * keep the pivot empty (the backward-compatible default).
     */
    private function syncVendorItems(RfqVendor $rv, Rfq $rfq, ?array $itemIds): void
    {
        if ($itemIds === null) {
            return; // caller didn't scope — leave the vendor on "all items".
        }

        $allIds = $rfq->items()->pluck('id')->all();
        $valid = array_values(array_intersect(array_map('intval', $itemIds), $allIds));

        if (count($valid) === 0 || count($valid) === count($allIds)) {
            $rv->items()->detach(); // all items → no rows.

            return;
        }

        $rv->items()->sync($valid);
    }

    private function syncItems(Rfq $rfq, array $items): void
    {
        foreach (array_values($items) as $i => $item) {
            $rfq->items()->create($this->itemAttributes($item, $i));
        }
    }
}
