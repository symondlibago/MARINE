import axios from 'axios';

const api = axios.create({
  baseURL: 'https://marine-production.up.railway.app',
  headers: {
    'Accept': 'application/json',
    'Content-Type': 'application/json',
  }
});

// Local development — swap the two blocks over, and swap them BACK before pushing.
// const api = axios.create({
//   baseURL: 'http://localhost:8000',
//   headers: {
//     'Accept': 'application/json',
//     'Content-Type': 'application/json',
//   }
// });

// Interceptor to attach the token from LocalStorage to every request
api.interceptors.request.use(config => {
  const token = localStorage.getItem('auth_token');
  if (token) {
    config.headers.Authorization = `Bearer ${token}`;
  }
  return config;
});

/**
 * Which operation's documents a portal screen is looking at.
 *
 * Two operations share one set of books. The buying screens — enquiries,
 * offers, purchase orders, invoices, the accounting — are one set of
 * components, mounted in two places: under /portal, where they show everything
 * the company does, and under /inventory, where they show the fleet's own
 * documents only.
 *
 * Which of the two is decided by where the browser is, because that is what the
 * person is looking at. Standing in the fleet's pages you are looking at the
 * fleet; standing in the portal you are looking at the whole business, which is
 * what the accountant files.
 *
 * Attached here, once, rather than in each screen: there are a dozen of them
 * and the one that forgot would quietly show the whole company's figures under
 * a provisions heading.
 */
api.interceptors.request.use(config => {
  if (!config.url?.startsWith('/api/portal')) return config;

  // An explicit ?origin= in the address wins, for a link that wants to pin the
  // view regardless of where it was followed from.
  const asked = new URLSearchParams(window.location.search).get('origin');
  const origin = (asked === 'inventory' || asked === 'procurement')
    ? asked
    : (window.location.pathname.startsWith('/inventory') ? 'inventory' : null);

  if (origin) {
    config.params = { origin, ...(config.params || {}) };
  }

  return config;
});

/**
 * A token with no company on it lands on the chooser, not on an error.
 *
 * The server refuses any business request whose token does not say which set
 * of books it is working in — deliberately, because the alternative is a
 * default, and a default is how an invoice ends up in the wrong company's
 * accounts. That refusal is a state the app knows how to recover from: send
 * the person to choose.
 *
 * It happens in ordinary use. A tab left open while somebody switched company
 * in another one is holding a token that has been retired, and this is what
 * picks it up.
 */
api.interceptors.response.use(
  (response) => response,
  (error) => {
    if (error?.response?.status === 409 && error.response.data?.code === 'book_not_chosen') {
      try { localStorage.removeItem('book'); } catch { /* private window */ }

      // Guarded, or a page making several requests at once would try to
      // navigate several times over.
      if (!window.location.pathname.endsWith('/login')) {
        window.location.assign('/portal/login');
      }
    }

    return Promise.reject(error);
  }
);

const apiUrl = (path) => `/api${path}`;

export const authAPI = {
  // getCsrf is no longer required for Token Auth
  getCsrf: () => Promise.resolve(), 
  
  login: async (login, password) => {
    const response = await api.post(apiUrl('/login'), { login, password });
    if (response.data.access_token) {
        // Store token in LocalStorage
        localStorage.setItem('auth_token', response.data.access_token);
        // Signing in does not choose a company. The token this returns reaches
        // the account and nothing else — every business endpoint refuses it
        // until a book has been chosen. See App\Support\Books.
        localStorage.removeItem('book');
    }
    return response;
  },

  /**
   * Choose which company's books to work in.
   *
   * Returns a NEW token carrying that choice, which replaces the one from
   * login. The choice travels on the token rather than in a header, so it is
   * the server's to grant — a stale tab cannot claim to be in a book it was
   * never given. Switching company means coming back through here.
   */
  chooseBook: async (book) => {
    const response = await api.post(apiUrl('/books/choose'), { book });
    if (response.data.access_token) {
        localStorage.setItem('auth_token', response.data.access_token);
        localStorage.setItem('book', response.data.book);
    }
    return response;
  },

  logout: async () => {
    const response = await api.post(apiUrl('/logout'));
    localStorage.removeItem('auth_token');
    sessionStorage.removeItem('user_name');
    sessionStorage.removeItem('user_role');
    return response;
  },

  getUser: () => api.get(apiUrl('/user')),
  updateProfile: (name) => api.post(apiUrl('/user/update-profile'), { name }),
  updatePassword: (current_password, password, password_confirmation) => 
    api.post(apiUrl('/user/update-password'), { current_password, password, password_confirmation }),
  initiateEmailUpdate: (new_email, password) => 
    api.post(apiUrl('/user/email/initiate'), { new_email, password }),
  completeEmailUpdate: (otp) => 
    api.post(apiUrl('/user/email/complete'), { otp }),
};

export const mediaAPI = {
  getAll: () => api.get(apiUrl('/media')),
  uploadItem: (formData) => api.post(apiUrl('/media/upload'), formData, {
    headers: { 'Content-Type': 'multipart/form-data' },
  }),
  updateCategory: (id, data) => api.put(apiUrl(`/media/category/${id}`), data),
  deleteItem: (id) => api.delete(apiUrl(`/media/item/${id}`)),
  deleteCategory: (id) => api.delete(apiUrl(`/media/category/${id}`)),
};

export const updatesAPI = {
  getAll: () => api.get(apiUrl('/updates')),
  create: (formData) => api.post(apiUrl('/updates'), formData, {
    headers: { 'Content-Type': 'multipart/form-data' }
  }),
  update: (id, formData) => {
    formData.append('_method', 'PUT'); 
    return api.post(apiUrl(`/updates/${id}`), formData, {
        headers: { 'Content-Type': 'multipart/form-data' }
    });
  },
  delete: (id) => api.delete(apiUrl(`/updates/${id}`)),
};

// --- Procurement portal (staff, authenticated via the existing Sanctum token) ---
export const portalAPI = {
  // Phase 0 smoke endpoint; real procurement endpoints arrive in Phase 2.
  ping: () => api.get(apiUrl('/portal/ping')),
};

// --- Vendor quote magic link (public, NO auth) ---
export const quoteAPI = {
  get: (token) => api.get(apiUrl(`/quote/${token}`)),
  submit: (token, payload) => api.post(apiUrl(`/quote/${token}`), payload),
  uploadFiles: (token, formData) =>
    api.post(apiUrl(`/quote/${token}/attachments`), formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),
  deleteFile: (token, attachmentId) => api.delete(apiUrl(`/quote/${token}/attachments/${attachmentId}`)),
};

// --- Vendor purchase-order acceptance magic link (public, NO auth) ---
export const poAcceptanceAPI = {
  get: (token) => api.get(apiUrl(`/po/${token}`)),
  accept: (token, payload) => api.post(apiUrl(`/po/${token}/accept`), payload),
};

// --- Customer offer (quotation) acceptance magic link (public, NO auth) ---
export const offerAcceptanceAPI = {
  get: (token) => api.get(apiUrl(`/offer/${token}`)),
  accept: (token, payload) => api.post(apiUrl(`/offer/${token}/accept`), payload),
};

// --- Phase 1 masters (staff, authenticated) ---
export const vendorsAPI = {
  list: (params = {}) => api.get(apiUrl('/portal/vendors'), { params }),
  get: (id) => api.get(apiUrl(`/portal/vendors/${id}`)),
  create: (payload) => api.post(apiUrl('/portal/vendors'), payload),
  update: (id, payload) => api.put(apiUrl(`/portal/vendors/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/vendors/${id}`)),
};

// --- Phase 2: enquiries (RFQ spine) ---
export const rfqsAPI = {
  // status: 'open' or 'closed' to fetch one tab; omit it for every enquiry
  // (the dashboard needs the whole set to count and chart them).
  list: (params = {}) => api.get(apiUrl('/portal/rfqs'), { params }),
  get: (id) => api.get(apiUrl(`/portal/rfqs/${id}`)),
  create: (payload) => api.post(apiUrl('/portal/rfqs'), payload),
  update: (id, payload) => api.put(apiUrl(`/portal/rfqs/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/rfqs/${id}`)),
  send: (id, payload) => api.post(apiUrl(`/portal/rfqs/${id}/send`), payload),
  sendExternal: (id, payload) => api.post(apiUrl(`/portal/rfqs/${id}/send-external`), payload),
  compare: (id) => api.get(apiUrl(`/portal/rfqs/${id}/compare`)),
  saveAwards: (id, awards) => api.post(apiUrl(`/portal/rfqs/${id}/awards`), { awards }),
  finish: (id) => api.post(apiUrl(`/portal/rfqs/${id}/finish`)),
  updateQuoteRate: (quoteId, exchange_rate) =>
    api.patch(apiUrl(`/portal/quotes/${quoteId}`), { exchange_rate }),
  updateQuoteCurrency: (quoteId, currency) =>
    api.patch(apiUrl(`/portal/quotes/${quoteId}`), { currency }),
  updateQuoteNumber: (quoteId, quotation_number) =>
    api.patch(apiUrl(`/portal/quotes/${quoteId}`), { quotation_number }),
  saveVendorPrices: (quoteId, items) =>
    api.patch(apiUrl(`/portal/quotes/${quoteId}/prices`), { items }),
  // A vendor's quotation file (PDF/Word/Excel). Vendors upload their own through
  // their quote link; staff file one here for the vendors who just email it back.
  // Internal only — never attached to anything the customer receives.
  attachmentUrl: (quoteId, attachmentId) =>
    api.get(apiUrl(`/portal/quotes/${quoteId}/attachments/${attachmentId}`)),
  uploadQuoteFiles: (quoteId, formData) =>
    api.post(apiUrl(`/portal/quotes/${quoteId}/attachments`), formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),
  deleteQuoteFile: (quoteId, attachmentId) =>
    api.delete(apiUrl(`/portal/quotes/${quoteId}/attachments/${attachmentId}`)),
  itemSuggestions: (q) => api.get(apiUrl('/portal/item-suggestions'), { params: q ? { q } : {} }),
  vendorAwardPdf: (id, vendorId) =>
    api.get(apiUrl(`/portal/rfqs/${id}/vendors/${vendorId}/award-pdf`), { responseType: 'blob' }),
  reopen: (id) => api.post(apiUrl(`/portal/rfqs/${id}/reopen`)),
  // Customer files on an enquiry (internal only — staff portal, never vendors)
  uploadFiles: (id, formData) =>
    api.post(apiUrl(`/portal/rfqs/${id}/attachments`), formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),
  deleteFile: (id, attachmentId) => api.delete(apiUrl(`/portal/rfqs/${id}/attachments/${attachmentId}`)),
  fileUrl: (id, attachmentId) => api.get(apiUrl(`/portal/rfqs/${id}/attachments/${attachmentId}`)),
  // Files on ONE line item. These are the vendor-facing ones: they travel with
  // their line, reaching only the vendors asked to quote it.
  uploadItemFiles: (id, itemId, formData) =>
    api.post(apiUrl(`/portal/rfqs/${id}/items/${itemId}/attachments`), formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),
  itemFileUrl: (id, itemId, attachmentId) =>
    api.get(apiUrl(`/portal/rfqs/${id}/items/${itemId}/attachments/${attachmentId}`)),
  deleteItemFile: (id, itemId, attachmentId) =>
    api.delete(apiUrl(`/portal/rfqs/${id}/items/${itemId}/attachments/${attachmentId}`)),
  enquiryVendorPdf: (id, vendorId) =>
    api.get(apiUrl(`/portal/rfqs/${id}/vendors/${vendorId}/enquiry-pdf`), { responseType: 'blob' }),
  // The quotation a vendor submitted, as a PDF (prices as they sent them).
  vendorQuotePdf: (id, vendorId) =>
    api.get(apiUrl(`/portal/rfqs/${id}/vendors/${vendorId}/quote-pdf`), { responseType: 'blob' }),
  // Correct a vendor's submitted quotation in one atomic save.
  updateVendorQuote: (id, vendorId, payload) =>
    api.patch(apiUrl(`/portal/rfqs/${id}/vendors/${vendorId}/quote`), payload),
  summaryPdf: (id) => api.get(apiUrl(`/portal/rfqs/${id}/quotation-pdf`), { responseType: 'blob' }),
};

// --- Phase 3: purchase orders (awards -> POs to vendors) ---
export const purchaseOrdersAPI = {
  list: (params = {}) => api.get(apiUrl('/portal/purchase-orders'), { params }),
  get: (id) => api.get(apiUrl(`/portal/purchase-orders/${id}`)),
  generate: (rfqId, payload = {}) => api.post(apiUrl(`/portal/rfqs/${rfqId}/purchase-orders`), payload),
  // A purchase with no enquiry behind it — office items, tools, anything bought directly.
  createDirect: (payload) => api.post(apiUrl('/portal/purchase-orders'), payload),
  update: (id, payload) => api.patch(apiUrl(`/portal/purchase-orders/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/purchase-orders/${id}`)),
  pdf: (id) => api.get(apiUrl(`/portal/purchase-orders/${id}/pdf`), { responseType: 'blob' }),
  finalInvoice: (id) => api.get(apiUrl(`/portal/purchase-orders/${id}/final-invoice`), { responseType: 'blob' }),
  email: (id) => api.post(apiUrl(`/portal/purchase-orders/${id}/email`)),
  // New flow: each PO gets its own delivery order
  createDeliveryOrder: (id) => api.post(apiUrl(`/portal/purchase-orders/${id}/delivery-order`)),
  uploadFiles: (id, formData) =>
    api.post(apiUrl(`/portal/purchase-orders/${id}/attachments`), formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),
  deleteFile: (id, attachmentId) => api.delete(apiUrl(`/portal/purchase-orders/${id}/attachments/${attachmentId}`)),
  attachmentUrl: (id, attachmentId) => api.get(apiUrl(`/portal/purchase-orders/${id}/attachments/${attachmentId}`)),
};

// --- Credit memos: credit part of an issued invoice back to the customer ---
export const creditMemosAPI = {
  list: (params = {}) => api.get(apiUrl('/portal/credit-memos'), { params }),
  // Issued invoices a memo can be raised against, and one invoice's lines.
  creditableInvoices: (params = {}) => api.get(apiUrl('/portal/credit-memos/creditable-invoices'), { params }),
  invoiceLines: (invoiceId) => api.get(apiUrl(`/portal/credit-memos/invoice/${invoiceId}/lines`)),
  saveForInvoice: (invoiceId, payload) => api.post(apiUrl(`/portal/invoices/${invoiceId}/credit-memo`), payload),
  get: (id) => api.get(apiUrl(`/portal/credit-memos/${id}`)),
  update: (id, payload) => api.patch(apiUrl(`/portal/credit-memos/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/credit-memos/${id}`)),
  pdf: (id) => api.get(apiUrl(`/portal/credit-memos/${id}/pdf`), { responseType: 'blob' }),
};

// --- Return notes: goods returned to a vendor (credits the PO payable) ---
export const returnNotesAPI = {
  list: (params = {}) => api.get(apiUrl('/portal/return-notes'), { params }),
  get: (id) => api.get(apiUrl(`/portal/return-notes/${id}`)),
  saveForPo: (poId, payload) => api.post(apiUrl(`/portal/purchase-orders/${poId}/return-note`), payload),
  update: (id, payload) => api.patch(apiUrl(`/portal/return-notes/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/return-notes/${id}`)),
  pdf: (id) => api.get(apiUrl(`/portal/return-notes/${id}/pdf`), { responseType: 'blob' }),
  email: (id) => api.post(apiUrl(`/portal/return-notes/${id}/email`)),
};

// --- Offers: customer quotation with markup (built from an enquiry's awards) ---
export const offersAPI = {
  list: () => api.get(apiUrl('/portal/offers')),
  get: (id) => api.get(apiUrl(`/portal/offers/${id}`)),
  generate: (rfqId) => api.post(apiUrl(`/portal/rfqs/${rfqId}/offer`)),
  update: (id, payload) => api.patch(apiUrl(`/portal/offers/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/offers/${id}`)),
  // Deletes the line from the quotation AND the enquiry line behind it, at
  // once — not deferred until the form is saved.
  removeItem: (id, itemId) => api.delete(apiUrl(`/portal/offers/${id}/items/${itemId}`)),
  pdf: (id) => api.get(apiUrl(`/portal/offers/${id}/pdf`), { responseType: 'blob' }),
  // Pro-forma for payment in advance — amendable, unlike the final invoice.
  proforma: (id) => api.get(apiUrl(`/portal/offers/${id}/proforma`), { responseType: 'blob' }),
  email: (id) => api.post(apiUrl(`/portal/offers/${id}/email`)),
  // Re-pull line descriptions from the enquiry (the offer holds its own copy).
  syncEnquiry: (id) => api.post(apiUrl(`/portal/offers/${id}/sync-enquiry`)),
  // For a quotation already sent: back to draft and the enquiry's new lines
  // pulled in, in one call. Re-sending it to the customer stays manual.
  reopenAndSync: (id) => api.post(apiUrl(`/portal/offers/${id}/reopen-sync`)),
};

// --- Delivery Orders: customer order + delivery address (from an accepted offer) ---
export const deliveryOrdersAPI = {
  list: () => api.get(apiUrl('/portal/delivery-orders')),
  get: (id) => api.get(apiUrl(`/portal/delivery-orders/${id}`)),
  generate: (offerId) => api.post(apiUrl(`/portal/offers/${offerId}/delivery-order`)),
  update: (id, payload) => api.patch(apiUrl(`/portal/delivery-orders/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/delivery-orders/${id}`)),
  pdf: (id) => api.get(apiUrl(`/portal/delivery-orders/${id}/pdf`), { responseType: 'blob' }),
  proforma: (id) => api.get(apiUrl(`/portal/delivery-orders/${id}/proforma`), { responseType: 'blob' }),

  // Proof of delivery — the copy the vessel signed. Internal only: these are
  // never attached to a customer email. R2 is private, so opening a file means
  // asking for a short-lived signed URL first.
  uploadFiles: (id, formData) =>
    api.post(apiUrl(`/portal/delivery-orders/${id}/attachments`), formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),
  fileUrl: (id, attachmentId) => api.get(apiUrl(`/portal/delivery-orders/${id}/attachments/${attachmentId}/url`)),
  removeFile: (id, attachmentId) => api.delete(apiUrl(`/portal/delivery-orders/${id}/attachments/${attachmentId}`)),
};

// --- Customer invoices (money in): from an offer, or a direct invoice ---
export const invoicesAPI = {
  list: () => api.get(apiUrl('/portal/invoices')),
  get: (id) => api.get(apiUrl(`/portal/invoices/${id}`)),
  createDirect: (payload = {}) => api.post(apiUrl('/portal/invoices'), payload),
  fromOffer: (offerId) => api.post(apiUrl(`/portal/offers/${offerId}/invoice`)),
  update: (id, payload) => api.patch(apiUrl(`/portal/invoices/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/invoices/${id}`)),
  // params: { currency, rate } adds a second money column converted at that
  // rate — for customers who reconcile in a currency they are not billed in.
  pdf: (id, params = {}) =>
    api.get(apiUrl(`/portal/invoices/${id}/pdf`), { params, responseType: 'blob' }),
  email: (id) => api.post(apiUrl(`/portal/invoices/${id}/email`)),
};

// --- Local backup: the copy of each document kept in a folder on a staff PC ---
// Every call is a GET. Mirroring a document never changes it, so the buttons
// behind these are safe to press on anything, as often as you like.
const backupSlug = (type) => String(type).replace(/_/g, '-');

export const backupAPI = {
  // Everything that could be mirrored. What is already on disk is worked out
  // in the browser, against that machine's own _index.csv.
  pending: () => api.get(apiUrl('/portal/backup/pending')),
  // What one document's folder should contain: the text files inline, and an
  // index per PDF/attachment to fetch with file() below.
  manifest: (type, id) => api.get(apiUrl(`/portal/backup/${backupSlug(type)}/${id}`)),
  file: (type, id, index) =>
    api.get(apiUrl(`/portal/backup/${backupSlug(type)}/${id}/file/${index}`), { responseType: 'blob' }),
  // The same folder as a ZIP — for a browser that cannot write to disk.
  zip: (type, id) =>
    api.get(apiUrl(`/portal/backup/${backupSlug(type)}/${id}/zip`), { responseType: 'blob' }),
};

// --- Staff management (super admin only) ---
export const usersAPI = {
  list: () => api.get(apiUrl('/portal/users')),
  create: (payload) => api.post(apiUrl('/portal/users'), payload),
  update: (id, payload) => api.patch(apiUrl(`/portal/users/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/users/${id}`)),
};

// --- Sent log (proof of document emails sent) ---
export const sentLogsAPI = {
  list: (params = {}) => api.get(apiUrl('/portal/sent-logs'), { params }),
};

// --- Reports / analytics ---
export const reportsAPI = {
  spend: (params = {}) => api.get(apiUrl('/portal/reports/spend'), { params }),
  vendors: (params = {}) => api.get(apiUrl('/portal/reports/vendors'), { params }),
  pipeline: (params = {}) => api.get(apiUrl('/portal/reports/pipeline'), { params }),
  accounting: (params = {}) => api.get(apiUrl('/portal/reports/accounting'), { params }),
  // Statement of account: search parties, then pull one party's ledger.
  statementParties: (params = {}) => api.get(apiUrl('/portal/reports/statements'), { params }),
  statement: (type, id, params = {}) => api.get(apiUrl(`/portal/reports/statements/${type}/${id}`), { params }),
  // Statement of account as a PDF — what gets emailed to chase a debt.
  statementPdf: (type, id, params = {}) =>
    api.get(apiUrl(`/portal/reports/statements/${type}/${id}/pdf`), { params, responseType: 'blob' }),

  // Open entries: every party with a balance, as of a chosen date.
  openEntries: (params = {}) => api.get(apiUrl('/portal/reports/open-entries'), { params }),
  openEntriesPdf: (params = {}) =>
    api.get(apiUrl('/portal/reports/open-entries/pdf'), { params, responseType: 'blob' }),
  // Full history across every party — invoices, credit notes and payments.
  ledgerEntries: (params = {}) => api.get(apiUrl('/portal/reports/ledger-entries'), { params }),
};

// --- Accounting: the nine screens that replace the hand-kept workbook ---
// Every one of these is read-only on the server; nothing here can alter a
// document. Each takes { from, to } (and the registers also take q).
export const accountingAPI = {
  // Stamp today's rate onto every document still without one, in one call.
  // New documents take a rate when they are saved; this is for the backlog.
  // restamp: also rewrite rates that are already stored, at today's. Opt-in —
  // it restates figures that may already have been reported.
  // Always scoped to a date range, so re-stamping December cannot reach back
  // and re-convert January at December's rate.
  fillRates: (params = {}) =>
    api.post(apiUrl('/portal/accounting/fill-rates'), null, { params }),
  chart: () => api.get(apiUrl('/portal/accounting/chart')),
  salesInvoices: (params = {}) => api.get(apiUrl('/portal/accounting/sales-invoices'), { params }),
  purchaseInvoices: (params = {}) => api.get(apiUrl('/portal/accounting/purchase-invoices'), { params }),
  gstSummary: (params = {}) => api.get(apiUrl('/portal/accounting/gst-summary'), { params }),
  trialBalance: (params = {}) => api.get(apiUrl('/portal/accounting/trial-balance'), { params }),
  balanceSheet: (params = {}) => api.get(apiUrl('/portal/accounting/balance-sheet'), { params }),
  incomeStatement: (params = {}) => api.get(apiUrl('/portal/accounting/income-statement'), { params }),
  arAgeing: (params = {}) => api.get(apiUrl('/portal/accounting/ar-ageing'), { params }),
  apAgeing: (params = {}) => api.get(apiUrl('/portal/accounting/ap-ageing'), { params }),
  parties: (params = {}) => api.get(apiUrl('/portal/accounting/parties'), { params }),
};

// --- Document numbering (super admin) ---
export const documentSeriesAPI = {
  list: () => api.get(apiUrl('/portal/document-series')),
  setNext: (key, payload) => api.patch(apiUrl(`/portal/document-series/${key}`), payload),
};

// --- Payments: bank receipts from customers, payments out to vendors ---
export const paymentsAPI = {
  list: (params = {}) => api.get(apiUrl('/portal/payments'), { params }),
  // Invoices / POs that still have a balance, ready to be ticked off.
  openDocuments: (type, id) => api.get(apiUrl(`/portal/payments/open/${type}/${id}`)),
  create: (payload) => api.post(apiUrl('/portal/payments'), payload),
  update: (id, payload) => api.patch(apiUrl(`/portal/payments/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/payments/${id}`)),

  // Bank slips / invoice copies. R2 is private, so opening a file means
  // asking for a short-lived signed URL first.
  uploadFiles: (id, formData) =>
    api.post(apiUrl(`/portal/payments/${id}/attachments`), formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    }),
  fileUrl: (id, attachmentId) => api.get(apiUrl(`/portal/payments/${id}/attachments/${attachmentId}/url`)),
  removeFile: (id, attachmentId) => api.delete(apiUrl(`/portal/payments/${id}/attachments/${attachmentId}`)),
};

// --- Operating expenses (business overhead: rent, salaries, software…) ---
export const operatingExpensesAPI = {
  list: () => api.get(apiUrl('/portal/operating-expenses')),
  create: (payload) => api.post(apiUrl('/portal/operating-expenses'), payload),
  update: (id, payload) => api.patch(apiUrl(`/portal/operating-expenses/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/operating-expenses/${id}`)),
};

// --- Customers master (for outgoing documents) ---
export const customersAPI = {
  list: (params = {}) => api.get(apiUrl('/portal/customers'), { params }),
  get: (id) => api.get(apiUrl(`/portal/customers/${id}`)),
  create: (payload) => api.post(apiUrl('/portal/customers'), payload),
  update: (id, payload) => api.put(apiUrl(`/portal/customers/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/customers/${id}`)),
};

// --- Documents: invoice / quotation / enquiry / delivery note (one template) ---
export const documentsAPI = {
  list: (params = {}) => api.get(apiUrl('/portal/documents'), { params }),
  get: (id) => api.get(apiUrl(`/portal/documents/${id}`)),
  nextNumber: (type) => api.get(apiUrl('/portal/documents/next-number'), { params: { type } }),
  create: (payload) => api.post(apiUrl('/portal/documents'), payload),
  update: (id, payload) => api.put(apiUrl(`/portal/documents/${id}`), payload),
  remove: (id) => api.delete(apiUrl(`/portal/documents/${id}`)),
  pdf: (id) => api.get(apiUrl(`/portal/documents/${id}/pdf`), { responseType: 'blob' }),
};

// --- Live FX rates (server-side lookup, used by the Compare & Award grid) ---
export const fxAPI = {
  // The rate a document is booked at. Always ask the server rather than
  // working one out from the rate table — see FxController::toBase().
  toBase: (currency) => api.get(apiUrl('/portal/fx-rates/to-base'), { params: { currency } }),
  rates: (base) => api.get(apiUrl('/portal/fx-rates'), { params: { base } }),
};

// Convenience helper: is a staff auth token present?
export const isAuthenticated = () => !!localStorage.getItem('auth_token');

export default api;
