<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\Pesanan;
use App\Models\User;
use App\Services\InvoiceService;
use App\Support\DocumentFilename;
use App\Support\ProductionInvoiceDocumentAmounts;
use App\Services\Export\DocumentDocxService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Validation\ValidationException;

class InvoiceController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $invoices = Invoice::query()
            ->with([
                'jobTicket.customer',
                'jobTicket.companyProfile',
                'jobTicket.pesanans.workflowStatus',
                'items',
                'sample.pesanan',
                'payments',
            ])
            ->latest()
            ->get()
            ->map(fn ($invoice) => $this->mapInvoice($invoice))
            ->values();

        // $eligibleJobTickets = Pesanan::query()
        //     ->with([
        //         'customer',
        //         'workflowStatus',
        //         'quotations',
        //         'invoices.payments',
        //     ])
        //     ->latest()
        //     ->get()
        //     ->map(fn ($pesanan) => $this->mapEligibleJobTicket($pesanan))
        //     ->filter(fn ($ticket) => count($ticket['available_invoice_categories']) > 0)
        //     ->values();

        return Inertia::render('admin/invoices/Index', [
            'invoices' => $invoices,
            // 'eligibleJobTickets' => $eligibleJobTickets,
        ]);
    }

    private function mapInvoice(Invoice $invoice): array
    {
        $jobTicket = $invoice->jobTicket;
        $payments = $invoice->payments ?? collect();

        $customerName = $jobTicket?->customer?->nama ?: $jobTicket?->customer_nama_snapshot;
        $customerCompany = $jobTicket?->customer?->nama_perusahaan ?: $jobTicket?->customer_perusahaan_snapshot;

        $articles = ($invoice->items ?? collect())
            ->pluck('item_name')
            ->filter(fn ($name) => filled($name))
            ->map(fn ($name) => trim((string) $name))
            ->unique()
            ->values();

        if ($articles->isEmpty() && $invoice->sample?->pesanan) {
            $sampleProduct = $invoice->sample->pesanan->requested_product_name ?: $invoice->sample->pesanan->produk;
            if (filled($sampleProduct)) {
                $articles = collect([trim((string) $sampleProduct)]);
            }
        }

        if ($articles->isEmpty() && $jobTicket) {
            $articles = ($jobTicket->pesanans ?? collect())
                ->map(fn ($pesanan) => $pesanan->requested_product_name ?: $pesanan->produk)
                ->filter(fn ($name) => filled($name))
                ->map(fn ($name) => trim((string) $name))
                ->unique()
                ->values();
        }

        return [
            'id' => $invoice->id,

            'job_ticket_id' => $invoice->job_ticket_id,

            'jobTicket' => $jobTicket ? [
                'id' => $jobTicket->id,
                'no_job_ticket' => $jobTicket->no_job_ticket,

                'customer' => [
                    'id' => $jobTicket->customer?->id,
                    'nama' => $customerName,
                    'nama_perusahaan' => $customerCompany,
                    'name' => $customerName,
                    'company' => $customerCompany,
                    'email' => $jobTicket->customer?->user?->email,
                    'no_hp' => $jobTicket->customer?->no_hp,
                ],

                'company_profile' => [
                    'id' => $jobTicket->companyProfile?->id,
                    'company_name' => $jobTicket->companyProfile?->company_name,
                    'company_type' => $jobTicket->companyProfile?->company_type,
                    'bank_type' => $jobTicket->companyProfile?->bank_type,
                    'account_number' => $jobTicket->companyProfile?->account_number,
                    'address' => $jobTicket->companyProfile?->address,
                ],

                'deadline' => $jobTicket->deadline,
                'customer_notes' => $jobTicket->customer_notes,
                'status' => $jobTicket->status,
                'created_at' => optional($jobTicket->created_at)->toDateTimeString(),
            ] : null,

            'articles' => $articles->all(),
            'articles_summary' => $articles->implode(', '),

            'no_invoice' => $invoice->no_invoice,

            'kategori_invoice' => $invoice->kategori_invoice,

            'total_tagihan' => (float) $invoice->total_tagihan,
            'dp_percentage' => (float) ($invoice->dp_percentage ?? 50.00),

            'status_tagihan' => $invoice->status_tagihan,

            'tgl_jatuh_tempo' => $invoice->tgl_jatuh_tempo,
            'customer_po_number' => $invoice->customer_po_number ?? $jobTicket?->customer_po_number,
            'notes' => $invoice->notes,

            'payments' => $payments->map(fn ($payment) => [

                'id' => $payment->id,

                'jumlah_bayar' => (float) $payment->jumlah_bayar,

                'amount' => (float) $payment->jumlah_bayar,

                'tgl_bayar' => $payment->tgl_bayar,

                'date' => $payment->tgl_bayar,

                'metode_pembayaran' => $payment->metode_pembayaran,

                'method' => $payment->metode_pembayaran,

                'status' => $payment->status,

                'verified_at' => optional($payment->verified_at)?->toDateTimeString(),

                'verified_by' => $payment->verified_by,

                'bukti_transfer_path' => $payment->bukti_transfer_path,

                'catatan_finance' => $payment->catatan_finance,

                'rejection_note' => $payment->rejection_note,

                'created_at' => optional($payment->created_at)->toDateTimeString(),

                'updated_at' => optional($payment->updated_at)->toDateTimeString(),

            ])->values(),

            // Legacy frontend
            'title' => $invoice->title ?? 'Invoice',

            'amount' => (float) $invoice->total_tagihan,

            'status' => $invoice->status_tagihan,

            'due_date' => $invoice->tgl_jatuh_tempo,

            'created_at' => optional($invoice->created_at)->toDateTimeString(),

            'updated_at' => optional($invoice->updated_at)->toDateTimeString(),
        ];
    }

    private function mapEligibleJobTicket(Pesanan $pesanan): array
    {
        $activeInvoices = $pesanan->invoices
            ->filter(fn ($invoice) => ! in_array($invoice->status_tagihan, ['cancelled', 'Cancelled']));

        $hasSampleInvoice = $activeInvoices
            ->contains(fn ($invoice) => $invoice->kategori_invoice === 'sample');

        $hasProductionInvoice = $activeInvoices
            ->contains(fn ($invoice) => $invoice->kategori_invoice === 'production');

        $workflow = $pesanan->workflowStatus;

        $availableCategories = [];

        if (($workflow?->quotation_approved ?? false) && ! $hasSampleInvoice) {
            $availableCategories[] = [
                'value' => 'sample',
                'label' => 'Sample',
                'default_amount' => $this->calculateSampleInvoiceAmount($pesanan),
            ];
        }

        if (($workflow?->sample_approved ?? false) && ! $hasProductionInvoice) {
            $availableCategories[] = [
                'value' => 'production',
                'label' => 'Production',
                'default_amount' => $this->calculateProductionInvoiceAmount($pesanan),
            ];
        }

        return [
            'id' => $pesanan->id,
            'no_job_ticket' => $pesanan->no_job_ticket,
            'produk' => $pesanan->requested_product_name ?: $pesanan->produk,
            'customer' => $pesanan->customer?->nama_perusahaan
                ?? $pesanan->customer?->nama
                ?? $pesanan->customer_perusahaan_snapshot
                ?? '-',
            'quantity' => (int) ($pesanan->quantity ?: $pesanan->q ?: 0),
            'sample_qty' => (int) ($pesanan->sample_qty ?: 1),
            'harga_jual_per_pcs' => (float) ($pesanan->harga_jual_per_pcs ?: 0),
            'available_invoice_categories' => $availableCategories,
        ];
    }

    private function calculateSampleInvoiceAmount(Pesanan $pesanan): float
    {
        $sampleQty = (int) ($pesanan->sample_qty ?: 1);
        $pricePerPcs = (float) ($pesanan->harga_jual_per_pcs ?: 0);

        return $sampleQty * $pricePerPcs;
    }

    private function calculateProductionInvoiceAmount(Pesanan $pesanan): float
    {
        $quotation = $pesanan->quotations()
            ->where('status', 'approved')
            ->latest()
            ->first();

        if ($quotation) {
            return (float) $quotation->grand_total;
        }

        $quantity = (int) ($pesanan->quantity ?: $pesanan->q ?: 0);
        $pricePerPcs = (float) ($pesanan->harga_jual_per_pcs ?: 0);

        return $quantity * $pricePerPcs;
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request, InvoiceService $invoiceService)
    {
        $validated = $request->validate([
            'pesanan_id' => ['required', 'exists:pesanan,id'],
            'kategori_invoice' => ['required', 'in:sample,production'],
            'total_tagihan' => ['required', 'numeric', 'min:1'],
            'dp_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'tgl_jatuh_tempo' => ['nullable', 'date'],
            'title' => ['nullable', 'string', 'max:255'],
            'customer_po_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
        ]);

        $pesanan = Pesanan::with(['workflowStatus', 'invoices', 'jobTicket.quotations'])->findOrFail($validated['pesanan_id']);

        $exists = $pesanan->invoices()
            ->where('kategori_invoice', $validated['kategori_invoice'])
            ->whereNotIn('status_tagihan', ['cancelled', 'Cancelled'])
            ->exists();

        if ($exists) {
            throw ValidationException::withMessages([
                'error' => 'Job ticket ini sudah memiliki invoice aktif untuk kategori tersebut.'
            ]);
        }

        if ($validated['kategori_invoice'] === 'sample' && ! $pesanan->workflowStatus?->quotation_approved) {
            throw ValidationException::withMessages([
                'error' => 'Invoice sample hanya bisa dibuat setelah quotation approved.'
            ]);
        }

        if ($validated['kategori_invoice'] === 'production' && ! $pesanan->workflowStatus?->sample_approved) {
            throw ValidationException::withMessages([
                'error' => 'Invoice production hanya bisa dibuat setelah sample approved.'
            ]);
        }

        $createdInvoice = DB::transaction(function () use ($pesanan, $validated, $invoiceService) {
            $invoiceType = $validated['kategori_invoice'] === 'sample'
                ? InvoiceService::TYPE_SAMPLE
                : InvoiceService::TYPE_PROD;

            $dpPercentage = null;
            if ($validated['kategori_invoice'] === 'production') {
                if (array_key_exists('dp_percentage', $validated) && $validated['dp_percentage'] !== null && $validated['dp_percentage'] !== '') {
                    $dpPercentage = (float) $validated['dp_percentage'];
                } else {
                    $approvedQuotation = $pesanan->jobTicket?->quotations()
                        ->where('status', 'approved')
                        ->latest('id')
                        ->first();
                    $dpPercentage = (float) ($approvedQuotation?->dp_percentage ?? 50.00);
                }
            }

            $invoiceAttributes = [
                'kategori_invoice' => $validated['kategori_invoice'],
                'title' => $validated['title']
                    ?: ($validated['kategori_invoice'] === 'sample'
                        ? 'Invoice Sample - ' . ($pesanan->requested_product_name ?: $pesanan->produk)
                        : 'Invoice Production - ' . ($pesanan->requested_product_name ?: $pesanan->produk)),
                'total_tagihan' => $validated['total_tagihan'],
                'status_tagihan' => 'unpaid',
                'tgl_jatuh_tempo' => now()->addDays(30)->toDateString(),
                'customer_po_number' => $validated['customer_po_number'] ?? $pesanan->jobTicket?->customer_po_number,
                'notes' => $validated['notes'] ?? null,
            ];

            if ($dpPercentage !== null) {
                $invoiceAttributes['dp_percentage'] = $dpPercentage;
            }

            $createdInvoice = $invoiceService->createWithGeneratedNumber(
                $invoiceType,
                fn (string $noInvoice) => $pesanan->invoices()->create([
                    ...$invoiceAttributes,
                    'no_invoice' => $noInvoice,
                ])
            );

            // Otomatis surat jalan harus sudah digenerate jauh sebelum masuk ke proses delivery
            if ($pesanan->jobTicket) {
                try {
                    app(\App\Services\Delivery\SuratJalanService::class)->createOrUpdateForJobTicket($pesanan->jobTicket);
                } catch (\Throwable $e) {}
            }

            $workflowPayload = [];

            if ($validated['kategori_invoice'] === 'sample') {
                $workflowPayload['sample_invoice_created'] = true;
            }

            if ($validated['kategori_invoice'] === 'production') {
                $workflowPayload['production_invoice_created'] = true;
                $workflowPayload['production_dp_paid'] = $dpPercentage <= 0;
                $workflowPayload['final_payment_paid'] = false;
            }

            if ($workflowPayload) {
                $pesanan->workflowStatus()->updateOrCreate(
                    ['pesanan_id' => $pesanan->id],
                    $workflowPayload
                );
            }

            $pesanan->jobTicket->workflowHistory()->create([
                'step' => 'invoice',
                'action' => 'manual_created',
                'user_id' => Auth::id(),
                'notes' => 'Invoice manual dibuat dari menu Invoice.',
            ]);

            return $createdInvoice;
        }, 3);

        try {
            app(\App\Services\Accounting\AccountingSyncService::class)->syncInvoice($createdInvoice);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Auto-journal manual invoice #{$createdInvoice->id} gagal: " . $e->getMessage());
        }

        return back()->with('success', 'Invoice berhasil dibuat.');
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        //
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id, InvoiceService $invoiceService)
    {
        $request->validate([
            'total_tagihan' => ['required', 'numeric', 'min:0'],
            'tgl_jatuh_tempo' => ['nullable', 'date'],
            'customer_po_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string'],
        ]);

        $invoice = Invoice::with([
            'payments',
            'sample.pesanan.workflowStatus',
            'jobTicket.pesanans.workflowStatus',
        ])->findOrFail($id);

        $hasVerifiedPayment = $invoice->payments()
            ->where('status', 'verified')
            ->exists();

        if ($hasVerifiedPayment) {
            throw ValidationException::withMessages([
                'error' => 'Invoice tidak dapat diedit karena sudah memiliki payment terverifikasi.'
            ]);
        }

        if (in_array($invoice->status_tagihan, ['paid', 'Paid'])) {
            throw ValidationException::withMessages([
                'error' => 'Invoice lunas tidak bisa diedit.'
            ]);
        }

        if (in_array($invoice->status_tagihan, ['cancelled', 'Cancelled'])) {
            throw ValidationException::withMessages([
                'error' => 'Invoice yang sudah dibatalkan tidak bisa diedit.'
            ]);
        }

        DB::transaction(function () use ($request, $invoice, $invoiceService){
            $updateData = [
                'total_tagihan' => $request->total_tagihan,
                'tgl_jatuh_tempo' => $request->tgl_jatuh_tempo,
            ];
            if ($request->has('customer_po_number')) {
                $updateData['customer_po_number'] = $request->customer_po_number;
            }
            if ($request->has('notes')) {
                $updateData['notes'] = $request->notes;
            }
            $invoice->update($updateData);

            $invoice = $invoiceService->recalculateStatus($invoice);

            $sample = $invoice->sample;
            if ($sample) {
                $sample->update([
                    'sample_price' => $request->total_tagihan,
                    'status' => 'waiting_payment',
                    'paid_at' => null,
                ]);

                $sample->pesanan->workflowStatus()->update([
                    'sample_paid' => false,
                ]);

                $sample->pesanan->jobTicket->workflowHistory()->create([
                    'step' => 'sample',
                    'action' => 'invoice_updated',
                    'user_id' => Auth::user()->id,
                    'notes' => 'Invoice sample diperbarui'
                ]);
            }
        });

        return back()->with('success', 'Invoice berhasil diperbarui.');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function cancel(string $id)
    {
        $invoice = Invoice::with([
            'payments',
            'sample.pesanan.workflowStatus',
            'jobTicket.pesanans.workflowStatus',
        ])->findOrFail($id);

        $hasVerifiedPayment = $invoice->payments()
            ->where('status', 'verified')
            ->exists();

        if ($hasVerifiedPayment) {
            abort(422, 'Invoice tidak bisa dibatalkan karena sudah memiliki payment terverifikasi');
        }

        if (in_array($invoice->status_tagihan, ['paid', 'Paid'])) {
            abort(422, 'Invoice lunas tidak bisa dibatalkan');
        }

        if (in_array($invoice->status_tagihan, ['cancelled', 'Cancelled'])) {
            abort(422, 'Invoice sudah dibatalkan');
        }

        DB::transaction(function() use ($invoice){
            $invoice->update([
                'status_tagihan' => 'cancelled',
            ]);

            $sample = $invoice->sample;
            if ($sample) {
                $sample->update([
                    'invoice_id' => null,
                    'is_chargeable' => false,
                    'status' => 'paid',
                    'paid_at' => now(),
                ]);

                $sample->pesanan->workflowStatus()->update([
                    'sample_paid' => true,
                ]);

                $sample->pesanan->jobTicket->workflowHistory()->create([
                    'step' => 'sample',
                    'action' => 'invoice_cancelled',
                    'user_id' => Auth::user()->id,
                    'notes' => 'Invoice sample dibatalkan. Sample dianggap tanpa biaya.', 
                ]);
            }

            if (
                in_array(strtolower((string) $invoice->kategori_invoice), ['production', 'produksi', 'dp_produksi'], true)
                && $invoice->jobTicket
            ) {
                $invoice->jobTicket->loadMissing('pesanans.workflowStatus');
                foreach ($invoice->jobTicket->pesanans as $pesanan) {
                    $pesanan->workflowStatus()->updateOrCreate(
                        ['pesanan_id' => $pesanan->id],
                        [
                            'production_invoice_created' => false,
                            'production_dp_paid' => false,
                            'final_payment_paid' => false,
                        ]
                    );
                }

                $invoice->jobTicket->workflowHistory()->create([
                    'step' => 'finance',
                    'action' => 'production_invoice_cancelled',
                    'user_id' => Auth::id(),
                    'notes' => "Invoice produksi {$invoice->no_invoice} dibatalkan.",
                ]);
            }
        }); 

        try {
            app(\App\Services\Accounting\AccountingSyncService::class)->voidInvoiceJournal($invoice);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Void journal invoice #{$invoice->id} gagal: " . $e->getMessage());
        }

        return back()->with('success', 'Invoice berhasil dibatalkan.');
    }

    public function print(Request $request, string $invoiceId)
    {
        $invoice = Invoice::with([
            'jobTicket.customer',
            'jobTicket.companyProfile',
            'jobTicket.quotations.companyProfile',
            'jobTicket.pesanans.sizeBreakdowns',
            'payments',
            'items.pesanan.sizeBreakdowns',
        ])->findOrFail($invoiceId);

        $documentType = $this->resolveValidatedDocumentType($request, $invoice);

        $verifiedPaid = (float) $invoice->payments
            ->where('status', 'verified')
            ->sum('jumlah_bayar');
        $dpPercentage = (float) ($invoice->dp_percentage ?? 50.00);
        $documentAmounts = $documentType
            ? ProductionInvoiceDocumentAmounts::calculate((float) $invoice->total_tagihan, $verifiedPaid, $dpPercentage)
            : null;

        $documentTotal = $documentType === 'dp'
            ? $documentAmounts['dp_total']
            : ($documentType === 'settlement'
                ? $documentAmounts['settlement_total']
                : (float) $invoice->total_tagihan);
        $documentDeliveryCost = $documentType === 'dp'
            ? (float) $invoice->delivery_cost * ($dpPercentage / 100)
            : ($documentType === 'settlement'
                ? (float) $invoice->delivery_cost * ((100 - $dpPercentage) / 100)
                : (float) $invoice->delivery_cost);
        $documentPaid = $documentType === 'dp'
            ? $documentAmounts['dp_paid']
            : ($documentType === 'settlement'
                ? $documentAmounts['settlement_paid']
                : $verifiedPaid);
        $documentRemaining = $documentType === 'dp'
            ? $documentAmounts['dp_remaining']
            : ($documentType === 'settlement'
                ? $documentAmounts['settlement_remaining']
                : max((float) $invoice->total_tagihan - $verifiedPaid, 0));
        $documentStatus = $invoice->status_tagihan;
        if ($documentType) {
            $documentStatus = in_array(strtolower((string) $invoice->status_tagihan), ['cancelled'], true)
                ? $invoice->status_tagihan
                : ($documentRemaining <= 0
                    ? 'paid'
                    : ($documentPaid > 0 ? 'partially_paid' : 'unpaid'));
        }
        $documentTitle = match ($documentType) {
            'dp' => 'DP Produksi',
            'settlement' => 'Pelunasan Produksi',
            'full' => 'Invoice',
            default => null,
        };

        $company = $invoice->jobTicket->customer_perusahaan_snapshot
            ?: $invoice->jobTicket->customer?->nama_perusahaan
            ?: $invoice->jobTicket->customer?->nama;
        $approvedQuotation = $invoice->jobTicket->quotations
            ->where('status', 'approved')
            ->sortByDesc('id')
            ->first();
        $companyProfile = $approvedQuotation?->companyProfile
            ?: $invoice->jobTicket->companyProfile;
        $articles = $invoice->items->pluck('item_name')->all();
        if (! $articles) {
            $articles = $invoice->jobTicket->pesanans
                ->map(fn ($pesanan) => $pesanan->requested_product_name ?: $pesanan->produk)
                ->all();
        }

        $dpLabelPct = round($dpPercentage, 2);
        $settlementLabelPct = round(100 - $dpPercentage, 2);

        $isPkp = $companyProfile && $companyProfile->company_type === 'pkp';
        $taxPercentage = $isPkp ? (float) ($companyProfile->tax_percentage ?? 0) : 0;
        $fullTax = (float) ($approvedQuotation?->tax ?? 0);
        if ($fullTax <= 0 && $isPkp && $taxPercentage > 0) {
            $baseAmount = max(0, (float) $invoice->total_tagihan - (float) $invoice->delivery_cost);
            $fullTax = round($baseAmount * ($taxPercentage / (100 + $taxPercentage)), 2);
        }

        $documentTax = $documentType === 'dp'
            ? round($fullTax * ($dpPercentage / 100), 2)
            : ($documentType === 'settlement'
                ? round($fullTax * ((100 - $dpPercentage) / 100), 2)
                : $fullTax);

        $fullSubtotal = (float) ($approvedQuotation?->subtotal ?? max(0, (float) $invoice->total_tagihan - $fullTax - (float) $invoice->delivery_cost));
        $documentSubtotal = $fullSubtotal;

        $owner = User::whereHas('roles', function ($query) {
            $query->where('name', 'Owner');
        })->first();

        $quotationNumber = $approvedQuotation?->quotation_number
            ?: $invoice->jobTicket?->quotations?->first()?->quotation_number;

        $customerPoNumber = $invoice->customer_po_number
            ?: $invoice->jobTicket?->customer_po_number;

        $suratJalan = $invoice->jobTicket?->latestSuratJalan
            ?: $invoice->jobTicket?->suratJalans?->first();

        if (! $suratJalan && $invoice->jobTicket) {
            try {
                $suratJalanService = app(\App\Services\Delivery\SuratJalanService::class);
                $suratJalan = $suratJalanService->createOrUpdateForJobTicket($invoice->jobTicket);
            } catch (\Throwable $e) {}
        }
        $suratJalanNumber = $suratJalan?->surat_jalan_number;

        $stampPath = $companyProfile?->stamp ? storage_path('app/public/' . $companyProfile->stamp) : null;
        $stamp = ($stampPath && file_exists($stampPath)) ? $stampPath : null;
        if (! $stamp) {
            $availableStamps = glob(storage_path('app/public/stamps/*.png'));
            if (! empty($availableStamps)) {
                $stamp = $availableStamps[0];
            }
        }

        $pdf = Pdf::loadView('pdf.invoices.show', [
            'invoice' => $invoice,
            'company' => $companyProfile,
            'companyProfile' => $companyProfile,
            'isPkp' => $isPkp,
            'taxPercentage' => $taxPercentage,
            'documentTax' => $documentTax,
            'documentSubtotal' => $documentSubtotal,
            'fullSubtotal' => $fullSubtotal,
            'items' => $invoice->items,
            'customer' => $invoice->jobTicket->customer,
            'payments' => $invoice->payments,
            'documentTitle' => $documentTitle,
            'documentTotal' => $documentTotal,
            'documentDeliveryCost' => $documentDeliveryCost,
            'documentPaid' => $documentPaid,
            'documentRemaining' => $documentRemaining,
            'documentStatus' => $documentStatus,
            'documentTotalLabel' => $documentType === 'dp'
                ? "Tagihan DP ({$dpLabelPct}%)"
                : ($documentType === 'settlement' ? "Tagihan Pelunasan ({$settlementLabelPct}%)" : ($documentType === 'full' ? 'Total Tagihan (100%)' : 'Total Amount')),
            'owner' => $owner,
            'quotationNumber' => $quotationNumber,
            'customerPoNumber' => $customerPoNumber,
            'suratJalanNumber' => $suratJalanNumber,
            'invoiceNotes' => $invoice->notes,
            'stamp' => $stamp,
        ])->setPaper('a4', 'portrait');

        return $pdf->stream(DocumentFilename::make(
            $invoice->no_invoice ?? 'invoice',
            $company,
            $articles,
            $documentTitle
        ));
    }

    /**
     * Export Invoice to Word (.docx) document
     */
    public function exportWord(Request $request, string $invoiceId, DocumentDocxService $docxService)
    {
        $invoice = Invoice::with([
            'jobTicket.customer',
            'jobTicket.companyProfile',
            'jobTicket.quotations.companyProfile',
            'jobTicket.pesanans.sizeBreakdowns',
            'jobTicket.latestSuratJalan',
            'items.pesanan.sizeBreakdowns',
            'items.pesanan.product',
            'payments',
        ])->findOrFail($invoiceId);

        $documentType = $this->resolveValidatedDocumentType($request, $invoice);
        $filePath = $docxService->generateInvoiceDocx($invoice, $documentType);

        $cleanNo = $invoice->no_invoice ? str_replace(['/', '\\'], '-', $invoice->no_invoice) : 'invoice';
        $fileName = "{$cleanNo}.docx";

        return response()->download($filePath, $fileName)->deleteFileAfterSend(true);
    }

    private function resolveValidatedDocumentType(Request $request, Invoice $invoice): ?string
    {
        $documentType = $request->query('document');
        if ($documentType === 'keseluruhan') {
            $documentType = 'full';
        }
        if (! in_array($documentType, ['dp', 'settlement', 'full'], true)) {
            return null;
        }

        $isProductionInvoice = in_array(
            strtolower((string) $invoice->kategori_invoice),
            ['production', 'produksi', 'dp_produksi'],
            true
        );

        if (! $isProductionInvoice) {
            abort(422, 'Dokumen DP, pelunasan, dan invoice hanya tersedia untuk invoice produksi.');
        }

        $dpPercentage = (float) ($invoice->dp_percentage ?? 50.00);
        if ($documentType === 'dp' && $dpPercentage <= 0) {
            abort(422, 'Invoice tanpa DP (0%) tidak memiliki dokumen tagihan DP. Gunakan dokumen Pelunasan atau Invoice.');
        }

        if ($documentType === 'settlement' && $dpPercentage >= 100) {
            abort(422, 'Invoice dengan pembayaran penuh di awal (100%) tidak memiliki dokumen tagihan pelunasan terpisah. Gunakan dokumen DP atau Invoice.');
        }

        return $documentType;
    }
}
