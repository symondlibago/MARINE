<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Http\Request;
use App\Http\Controllers\AccountingController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\MmsUpdateController;
use App\Http\Controllers\QuoteController;
use App\Http\Controllers\PublicPurchaseOrderController;
use App\Http\Controllers\PublicOfferController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\RfqController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\RfqPdfController;
use App\Http\Controllers\PurchaseOrderController;
use App\Http\Controllers\ReturnNoteController;
use App\Http\Controllers\SentLogController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\OfferController;
use App\Http\Controllers\CreditMemoController;
use App\Http\Controllers\CustomerInvoiceController;
use App\Http\Controllers\DeliveryOrderController;
use App\Http\Controllers\DocumentSeriesController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\OpenEntriesController;
use App\Http\Controllers\OperatingExpenseController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\FxController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Public Routes (Prefix will be /api/...)
Route::post('/login', [AuthController::class, 'login']);
Route::get('/media', [MediaController::class, 'index']);
Route::get('/updates', [MmsUpdateController::class, 'index']);

// Public vendor quote endpoints (magic link — NO auth). The {token} resolves to a
// single vendor's view of one enquiry via rfq_vendors.
Route::get('/quote/{token}', [QuoteController::class, 'show'])->where('token', '[A-Za-z0-9\-_]+');
Route::post('/quote/{token}', [QuoteController::class, 'submit'])->where('token', '[A-Za-z0-9\-_]+');
Route::post('/quote/{token}/attachments', [QuoteController::class, 'uploadAttachment'])->where('token', '[A-Za-z0-9\-_]+');
Route::delete('/quote/{token}/attachments/{attachment}', [QuoteController::class, 'deleteAttachment'])->where('token', '[A-Za-z0-9\-_]+');

// Public purchase-order acceptance (magic link — NO auth). The {token} resolves
// to one vendor's view of a single purchase order so they can confirm it.
Route::get('/po/{token}', [PublicPurchaseOrderController::class, 'show'])->where('token', '[A-Za-z0-9\-_]+');
Route::post('/po/{token}/accept', [PublicPurchaseOrderController::class, 'accept'])->where('token', '[A-Za-z0-9\-_]+');

// Public customer offer (quotation) acceptance (magic link — NO auth). The {token}
// resolves to one customer's view of a quotation so they can review and accept it.
Route::get('/offer/{token}', [PublicOfferController::class, 'show'])->where('token', '[A-Za-z0-9\-_]+');
Route::post('/offer/{token}/accept', [PublicOfferController::class, 'accept'])->where('token', '[A-Za-z0-9\-_]+');

// Protected Routes
Route::middleware(['auth:sanctum'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/user', [AuthController::class, 'user']);

    // Choosing which company's books to work in. Deliberately OUTSIDE the
    // 'book' middleware: this is the call you make when you have no book yet,
    // so requiring one would lock everybody out of choosing. It reads nothing
    // but the account, which lives on the identity connection either way.
    Route::post('/books/choose', [AuthController::class, 'chooseBook']);

    Route::post('/user/update-profile', [AuthController::class, 'updateProfile']);
    Route::post('/user/update-password', [AuthController::class, 'updatePassword']);

    Route::post('/user/email/initiate', [AuthController::class, 'initiateEmailUpdate']);
    Route::post('/user/email/complete', [AuthController::class, 'completeEmailUpdate']);

    // Media + MMS updates are SUPER ADMIN only (plain admins cannot upload/edit).
    Route::middleware(['active', 'role:super_admin'])->group(function () {
        Route::post('/media/upload', [MediaController::class, 'storeItem']);
        Route::put('/media/category/{id}', [MediaController::class, 'updateCategory']);
        Route::delete('/media/item/{id}', [MediaController::class, 'deleteItem']);
        Route::delete('/media/category/{id}', [MediaController::class, 'deleteCategory']);

        Route::post('/updates', [MmsUpdateController::class, 'store']);
        Route::put('/updates/{id}', [MmsUpdateController::class, 'update']);
        Route::delete('/updates/{id}', [MmsUpdateController::class, 'destroy']);
    });
});

// Authenticated staff portal API for the procurement module.
// Gated by Sanctum auth + active account + spatie role.
// page.access: an admin only reaches the screens they were given; which path
// belongs to which screen is defined in App\Support\PortalPages.
// 'book' decides which company's database every query below reads and writes.
// It runs after auth because it reads the access token, and it REFUSES a token
// that carries no book rather than defaulting to one — see ResolveBook.
Route::middleware(['auth:sanctum', 'active', 'role:super_admin|admin', 'page.access', 'book'])
    ->prefix('portal')
    ->group(function () {
        // Smoke endpoint — confirms auth + active + role gating works end to end.
        Route::get('/ping', function (Request $request) {
            return response()->json([
                'success' => true,
                'message' => 'portal pong',
                'data' => [
                    'user' => $request->user()->only(['id', 'name', 'email', 'role']),
                    'roles' => $request->user()->getRoleNames(),
                ],
            ]);
        });

        // Live FX rates (vendor currency -> enquiry currency on the compare grid)
        Route::get('fx-rates', [FxController::class, 'rates']);
        // The single source of a posting rate — see FxController::toBase().
        Route::get('fx-rates/to-base', [FxController::class, 'toBase']);

        // Phase 1 masters
        Route::apiResource('vendors', VendorController::class);

        // Phase 2 — enquiry (RFQ) spine
        Route::get('item-suggestions', [RfqController::class, 'itemSuggestions']);
        Route::apiResource('rfqs', RfqController::class);
        Route::get('rfqs/{rfq}/compare', [RfqController::class, 'compare']);
        Route::post('rfqs/{rfq}/send', [RfqController::class, 'send']);
        Route::post('rfqs/{rfq}/send-external', [RfqController::class, 'sendExternal']);
        Route::post('rfqs/{rfq}/awards', [RfqController::class, 'saveAwards']);
        Route::post('rfqs/{rfq}/finish', [RfqController::class, 'finish']);
        Route::post('rfqs/{rfq}/reopen', [RfqController::class, 'reopen']);
        Route::patch('quotes/{quote}', [RfqController::class, 'updateQuoteRate']);
        Route::patch('quotes/{quote}/prices', [RfqController::class, 'saveVendorPrices']);
        // A vendor's quotation file. Staff can file one themselves for the vendors
        // who just email theirs back. Internal — never reaches the customer.
        Route::get('quotes/{quote}/attachments/{attachment}', [RfqController::class, 'attachmentUrl']);
        Route::post('quotes/{quote}/attachments', [RfqController::class, 'uploadQuoteAttachments']);
        Route::delete('quotes/{quote}/attachments/{attachment}', [RfqController::class, 'deleteQuoteAttachment']);
        // Customer files on an enquiry — staff-only (internal, never shown to vendors)
        Route::post('rfqs/{rfq}/attachments', [RfqController::class, 'uploadAttachments']);
        Route::get('rfqs/{rfq}/attachments/{attachment}', [RfqController::class, 'rfqAttachmentUrl']);
        Route::delete('rfqs/{rfq}/attachments/{attachment}', [RfqController::class, 'deleteAttachment']);
        // Files on a single line item — these DO reach vendors, travelling with
        // whichever vendors are asked to quote that line.
        Route::post('rfqs/{rfq}/items/{item}/attachments', [RfqController::class, 'uploadItemAttachments']);
        Route::get('rfqs/{rfq}/items/{item}/attachments/{attachment}', [RfqController::class, 'itemAttachmentUrl']);
        Route::delete('rfqs/{rfq}/items/{item}/attachments/{attachment}', [RfqController::class, 'deleteItemAttachment']);
        Route::get('rfqs/{rfq}/vendors/{vendor}/enquiry-pdf', [RfqPdfController::class, 'enquiryVendor']);
        Route::get('rfqs/{rfq}/vendors/{vendor}/quote-pdf', [RfqPdfController::class, 'vendorQuote']);
        // Correct a vendor's submitted quotation (price, remark, currency, and
        // the enquiry line itself) in one atomic edit.
        Route::patch('rfqs/{rfq}/vendors/{vendor}/quote', [RfqController::class, 'updateVendorQuote']);
        Route::get('rfqs/{rfq}/vendors/{vendor}/award-pdf', [RfqPdfController::class, 'vendorAward']);
        Route::get('rfqs/{rfq}/quotation-pdf', [RfqPdfController::class, 'summary']);

        // Phase 3 — purchase orders (awards -> POs to vendors)
        Route::post('rfqs/{rfq}/purchase-orders', [PurchaseOrderController::class, 'generate']);
        Route::post('purchase-orders', [PurchaseOrderController::class, 'store']); // direct purchase, no enquiry
        Route::get('purchase-orders', [PurchaseOrderController::class, 'index']);
        Route::get('purchase-orders/{purchaseOrder}/pdf', [PurchaseOrderController::class, 'pdf']);
        Route::get('purchase-orders/{purchaseOrder}/final-invoice', [PurchaseOrderController::class, 'finalInvoice']);
        Route::post('purchase-orders/{purchaseOrder}/email', [PurchaseOrderController::class, 'email']);
        // New flow: each PO gets its own delivery order (PO first, then DO)
        Route::post('purchase-orders/{purchaseOrder}/delivery-order', [DeliveryOrderController::class, 'generateForPo']);
        Route::get('purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'show']);
        Route::patch('purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'update']);
        Route::delete('purchase-orders/{purchaseOrder}', [PurchaseOrderController::class, 'destroy']);

        // Purchase order attachments — vendor invoice + supporting files (R2)
        Route::post('purchase-orders/{purchaseOrder}/attachments', [PurchaseOrderController::class, 'uploadAttachment']);
        Route::get('purchase-orders/{purchaseOrder}/attachments/{attachment}', [PurchaseOrderController::class, 'attachmentUrl']);
        Route::delete('purchase-orders/{purchaseOrder}/attachments/{attachment}', [PurchaseOrderController::class, 'deleteAttachment']);

        // Return notes — goods returned to a vendor (credits the PO payable)
        Route::post('purchase-orders/{purchaseOrder}/return-note', [ReturnNoteController::class, 'storeForPo']);
        Route::get('return-notes', [ReturnNoteController::class, 'index']);
        Route::get('return-notes/{returnNote}/pdf', [ReturnNoteController::class, 'pdf']);
        Route::post('return-notes/{returnNote}/email', [ReturnNoteController::class, 'email']);
        Route::get('return-notes/{returnNote}', [ReturnNoteController::class, 'show']);
        Route::match(['put', 'patch'], 'return-notes/{returnNote}', [ReturnNoteController::class, 'update']);
        Route::delete('return-notes/{returnNote}', [ReturnNoteController::class, 'destroy']);

        // Offers — customer quotation with markup (built from an enquiry's awards)
        Route::post('rfqs/{rfq}/offer', [OfferController::class, 'generate']);
        Route::get('offers', [OfferController::class, 'index']);
        Route::get('offers/{offer}/pdf', [OfferController::class, 'pdf']);
        // Pro-forma straight off the quotation, for customers who pay up front
        // and never see a delivery order.
        Route::get('offers/{offer}/proforma', [OfferController::class, 'proforma']);
        Route::post('offers/{offer}/email', [OfferController::class, 'email']);
        Route::get('offers/{offer}', [OfferController::class, 'show']);
        Route::post('offers/{offer}/sync-enquiry', [OfferController::class, 'syncFromEnquiry']);
        // Same thing for a quotation already sent: back to draft and pulled in,
        // one step. Sending the corrected quotation on stays a separate act.
        Route::post('offers/{offer}/reopen-sync', [OfferController::class, 'reopenAndSync']);
        // Deleting a quotation line takes the enquiry line with it, and happens
        // straight away rather than waiting for the form to be saved.
        Route::delete('offers/{offer}/items/{item}', [OfferController::class, 'destroyItem']);
        Route::match(['put', 'patch'], 'offers/{offer}', [OfferController::class, 'update']);
        Route::delete('offers/{offer}', [OfferController::class, 'destroy']);

        // Customer invoices (money in) — from an accepted offer OR created directly
        Route::post('offers/{offer}/invoice', [CustomerInvoiceController::class, 'generateFromOffer']);
        Route::get('invoices', [CustomerInvoiceController::class, 'index']);
        Route::post('invoices', [CustomerInvoiceController::class, 'store']); // blank direct invoice
        Route::get('invoices/{invoice}/pdf', [CustomerInvoiceController::class, 'pdf']);
        Route::post('invoices/{invoice}/email', [CustomerInvoiceController::class, 'email']);
        Route::get('invoices/{invoice}', [CustomerInvoiceController::class, 'show']);
        Route::match(['put', 'patch'], 'invoices/{invoice}', [CustomerInvoiceController::class, 'update']);
        Route::delete('invoices/{invoice}', [CustomerInvoiceController::class, 'destroy']);

        // Credit memos — credit part of an issued invoice back (PDF only, no email)
        Route::post('invoices/{invoice}/credit-memo', [CreditMemoController::class, 'storeForInvoice']);
        Route::get('credit-memos', [CreditMemoController::class, 'index']);
        // Static segments before the {creditMemo} routes below, or "creditable"
        // would be read as a memo id.
        Route::get('credit-memos/creditable-invoices', [CreditMemoController::class, 'creditableInvoices']);
        Route::get('credit-memos/invoice/{invoice}/lines', [CreditMemoController::class, 'invoiceLines']);
        Route::get('credit-memos/{creditMemo}/pdf', [CreditMemoController::class, 'pdf']);
        Route::get('credit-memos/{creditMemo}', [CreditMemoController::class, 'show']);
        Route::patch('credit-memos/{creditMemo}', [CreditMemoController::class, 'update']);
        Route::delete('credit-memos/{creditMemo}', [CreditMemoController::class, 'destroy']);

        // Delivery Orders — customer order + delivery address (from an accepted offer)
        Route::post('offers/{offer}/delivery-order', [DeliveryOrderController::class, 'generate']);
        Route::get('delivery-orders', [DeliveryOrderController::class, 'index']);
        Route::get('delivery-orders/{deliveryOrder}/pdf', [DeliveryOrderController::class, 'pdf']);
        Route::get('delivery-orders/{deliveryOrder}/proforma', [DeliveryOrderController::class, 'proforma']);
        Route::get('delivery-orders/{deliveryOrder}', [DeliveryOrderController::class, 'show']);

        // Proof of delivery — the signed copy back from the vessel (R2).
        // Internal only: never attached to a customer email.
        Route::post('delivery-orders/{deliveryOrder}/attachments', [DeliveryOrderController::class, 'uploadAttachments']);
        Route::get('delivery-orders/{deliveryOrder}/attachments/{attachment}/url', [DeliveryOrderController::class, 'attachmentUrl']);
        Route::delete('delivery-orders/{deliveryOrder}/attachments/{attachment}', [DeliveryOrderController::class, 'deleteAttachment']);

        Route::match(['put', 'patch'], 'delivery-orders/{deliveryOrder}', [DeliveryOrderController::class, 'update']);
        Route::delete('delivery-orders/{deliveryOrder}', [DeliveryOrderController::class, 'destroy']);

        // Staff management — SUPER ADMIN only
        Route::middleware('role:super_admin')->group(function () {
            Route::get('users', [UserController::class, 'index']);
            Route::post('users', [UserController::class, 'store']);
            Route::match(['put', 'patch'], 'users/{user}', [UserController::class, 'update']);
            Route::delete('users/{user}', [UserController::class, 'destroy']);

            // Document numbering — changing where a series continues from.
            Route::get('document-series', [DocumentSeriesController::class, 'index']);
            Route::match(['put', 'patch'], 'document-series/{key}', [DocumentSeriesController::class, 'update']);
        });

        // Sent log — record/proof of every document email sent (visible to all staff)
        Route::get('sent-logs', [SentLogController::class, 'index']);

        // Accounting — the nine screens that replace the hand-kept workbook.
        // Read-only: nothing here writes, so no report can damage a document.
        Route::prefix('accounting')->group(function () {
            Route::get('chart', [AccountingController::class, 'chart']);
            Route::get('sales-invoices', [AccountingController::class, 'salesInvoices']);
            Route::get('purchase-invoices', [AccountingController::class, 'purchaseInvoices']);
            Route::get('gst-summary', [AccountingController::class, 'gstSummary']);
            Route::get('trial-balance', [AccountingController::class, 'trialBalance']);
            Route::get('balance-sheet', [AccountingController::class, 'balanceSheet']);
            Route::get('income-statement', [AccountingController::class, 'incomeStatement']);
            Route::get('ar-ageing', [AccountingController::class, 'arAgeing']);
            Route::get('ap-ageing', [AccountingController::class, 'apAgeing']);
            Route::get('parties', [AccountingController::class, 'parties']);
            // Stamp today's rate onto every document still without one, in one
            // go, rather than opening each in turn.
            Route::post('fill-rates', [AccountingController::class, 'fillRates']);
        });

        // Reports / analytics
        Route::get('reports/spend', [ReportsController::class, 'spend']);
        Route::get('reports/vendors', [ReportsController::class, 'vendors']);
        Route::get('reports/pipeline', [ReportsController::class, 'pipeline']);
        Route::get('reports/accounting', [ReportsController::class, 'accounting']);
        // Statement of account: search a customer or vendor, then open their ledger.
        Route::get('reports/statements', [ReportsController::class, 'statementParties']);
        Route::get('reports/statements/{type}/{id}', [ReportsController::class, 'statement'])
            ->whereIn('type', ['customer', 'vendor'])->whereNumber('id');
        // Statement of account as a PDF — what gets emailed to chase a debt.
        Route::get('reports/statements/{type}/{id}/pdf', [ReportsController::class, 'statementPdf'])
            ->whereIn('type', ['customer', 'vendor'])->whereNumber('id');

        // Open entries across every party at once, as of a chosen date.
        Route::get('reports/open-entries', [OpenEntriesController::class, 'index']);
        Route::get('reports/open-entries/pdf', [OpenEntriesController::class, 'pdf']);
        // The same sweep, but the full history rather than only what is open.
        Route::get('reports/ledger-entries', [OpenEntriesController::class, 'ledger']);

        // Payments — bank receipts from customers, payments out to vendors, and
        // the allocation of each against the invoices / POs it settles.
        Route::get('payments', [PaymentController::class, 'index']);
        Route::get('payments/open/{type}/{id}', [PaymentController::class, 'openDocuments'])
            ->whereIn('type', ['customer', 'vendor'])->whereNumber('id');
        Route::post('payments', [PaymentController::class, 'store']);
        Route::match(['put', 'patch'], 'payments/{payment}', [PaymentController::class, 'update']);
        Route::delete('payments/{payment}', [PaymentController::class, 'destroy']);
        // Bank slips / invoice copies filed against a payment (private on R2).
        Route::post('payments/{payment}/attachments', [PaymentController::class, 'uploadAttachments']);
        Route::get('payments/{payment}/attachments/{attachment}/url', [PaymentController::class, 'attachmentUrl']);
        Route::delete('payments/{payment}/attachments/{attachment}', [PaymentController::class, 'deleteAttachment']);

        // Operating expenses (business overhead — feeds the accounting net profit)
        Route::get('operating-expenses', [OperatingExpenseController::class, 'index']);
        Route::post('operating-expenses', [OperatingExpenseController::class, 'store']);
        Route::match(['put', 'patch'], 'operating-expenses/{operatingExpense}', [OperatingExpenseController::class, 'update']);
        Route::delete('operating-expenses/{operatingExpense}', [OperatingExpenseController::class, 'destroy']);

        // Cash to Master — direct, already-completed agent transactions.

        // Documents — customer/vendor invoices, quotations, enquiries, delivery notes
        Route::apiResource('customers', CustomerController::class);
        Route::get('documents/next-number', [DocumentController::class, 'nextNumber']);
        Route::get('documents', [DocumentController::class, 'index']);
        Route::post('documents', [DocumentController::class, 'store']);
        Route::get('documents/{document}/pdf', [DocumentController::class, 'pdf']);
        Route::get('documents/{document}', [DocumentController::class, 'show']);
        Route::match(['put', 'patch'], 'documents/{document}', [DocumentController::class, 'update']);
        Route::delete('documents/{document}', [DocumentController::class, 'destroy']);

        // Local backup — the copy kept in a folder on staff machines. All GET:
        // mirroring a document never changes it. 'pending' is declared first so
        // it is not swallowed as a {type}.
        Route::get('backup/pending', [BackupController::class, 'pending']);
        Route::get('backup/{type}/{id}', [BackupController::class, 'manifest']);
        Route::get('backup/{type}/{id}/file/{index}', [BackupController::class, 'file'])
            ->where('index', '[0-9]+');
        Route::get('backup/{type}/{id}/zip', [BackupController::class, 'zip']);
    });

// Vessel Provision Inventory — a separate operation with its own controllers,
// models and screens. Kept in its own route file so the two never tangle.
// Loaded only if present, so the procurement API still boots on an environment
// where the inventory module has not been deployed yet.
if (file_exists(__DIR__.'/inventory.php')) {
    require __DIR__.'/inventory.php';
}

// Payroll — likewise a separate operation, likewise optional at boot.
if (file_exists(__DIR__.'/payroll.php')) {
    require __DIR__.'/payroll.php';
}
