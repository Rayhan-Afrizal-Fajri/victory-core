<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use App\Models\JobTicket;
use App\Models\Quotation;
// use App\Models\Pesanan;
use App\Models\Supplier;
use App\Models\Product;
use App\Models\User;
use App\Models\CompanyProfile;
use App\Models\DefaultSizeBreakdown;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class JobTicketController extends Controller
{
    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        $user = Auth::user();
        $isAdmin = $user->can('dashboard.admin');
        $role = $user->roles->first()->name;

        $jobTicketsQuery = JobTicket::query()
            ->with([
                'customer',
                'pesanans.workflowStatus',
            ])
            ->latest();

        if (!$isAdmin) {
            $jobTicketsQuery->where('customer_id', $user->customer?->id);
        }

        $isOwner = $user->hasRole(['Owner', 'owner']);
        $canEdit = $user->can('job_tickets.edit') || $isOwner;
        $canDelete = $isOwner;

        $jobTickets = $jobTicketsQuery->get()->map(function ($ticket) use ($user, $canEdit, $canDelete) {
            $pesanans = $ticket->pesanans;
            
            // Hitung agregasi progress dari semua pesanan di dalam job ticket
            $totalProgress = 0;
            $allSampleAcc = true;
            $hasApproved = false;
            
            $produkNames = [];

            foreach ($pesanans as $pesanan) {
                $workflow = $pesanan->workflowStatus;
                $progressData = $this->calculateWorkflowProgress($workflow);
                
                $totalProgress += $progressData['percent'];
                
                if (!($workflow?->sample_approved)) {
                    $allSampleAcc = false;
                }
                
                if ($workflow?->quotation_approved) {
                    $hasApproved = true;
                }

                $produkNames[] = $pesanan->requested_product_name ?: $pesanan->produk;
            }

            $avgProgress = $pesanans->count() > 0 ? round($totalProgress / $pesanans->count()) : 0;

            return [
                'id' => $ticket->id,
                'no_job_ticket' => $ticket->no_job_ticket,
                'produk' => !empty($produkNames) ? implode(', ', array_unique($produkNames)) : '-',
                'customer' => $ticket->customer?->nama_perusahaan
                    ?? $ticket->customer?->nama
                    ?? $ticket->customer_perusahaan_snapshot
                    ?? '-',
                'qty' => (int) $pesanans->sum('q'),
                'deadline' => $ticket->deadline,
                'status_divisi' => $ticket->status ?? 'Order Entry',
                'acc_sample' => $pesanans->count() > 0 ? $allSampleAcc : false,
                'sales_name' => $ticket->sales_name ?? '-',
                'progress' => $avgProgress,
                'current_step' => $ticket->status ?? 'Menunggu Proses',
                'can_edit' => $canEdit,
                'can_delete' => $canDelete,
            ];
        });

        return Inertia::render('admin/job-tickets/Index', [
            'orders' => $jobTickets,
        ]);
    }

    private function calculateWorkflowProgress($workflow): array
    {
        $steps = [
            ['label' => 'Order Entry', 'weight' => 5, 'done' => fn ($w) => (bool) ($w?->order_entry ?? $w?->pesanan_id ?? false)],
            ['label' => 'Design', 'weight' => 10, 'done' => fn ($w) => (bool) ($w?->design_approved ?? false)],
            ['label' => 'Quotation', 'weight' => 10, 'done' => fn ($w) => (bool) ($w?->quotation_approved ?? false)],
            ['label' => 'Sample Payment', 'weight' => 7, 'done' => fn ($w) => (bool) ($w?->sample_paid ?? false)],
            ['label' => 'Purchasing', 'weight' => 10, 'done' => fn ($w) => (bool) ($w?->materials_purchased ?? false)],
            ['label' => 'Materials Received', 'weight' => 10, 'done' => fn ($w) => (bool) ($w?->materials_received ?? false)],
            ['label' => 'Sample Created', 'weight' => 8, 'done' => fn ($w) => (bool) ($w?->sample_created ?? false)],
            ['label' => 'Sample Delivered', 'weight' => 5, 'done' => fn ($w) => (bool) ($w?->sample_delivered ?? false)],
            ['label' => 'Sample Approved', 'weight' => 5, 'done' => fn ($w) => (bool) ($w?->sample_approved ?? false)],
            ['label' => 'Production Payment', 'weight' => 7, 'done' => fn ($w) => (bool) ($w?->production_dp_paid ?? false)],
            ['label' => 'Production Started', 'weight' => 5, 'done' => fn ($w) => (bool) ($w?->production_started ?? false)],
            ['label' => 'Production Completed', 'weight' => 8, 'done' => fn ($w) => (bool) ($w?->production_completed ?? false)],
            ['label' => 'QC Completed', 'weight' => 5, 'done' => fn ($w) => (bool) ($w?->qc_completed ?? false)],
            ['label' => 'Packing', 'weight' => 5, 'done' => fn ($w) => (bool) ($w?->packing_completed ?? false)],
            ['label' => 'Final Payment', 'weight' => 5, 'done' => fn ($w) => (bool) ($w?->final_payment_paid ?? false)],
            ['label' => 'Delivered', 'weight' => 3, 'done' => fn ($w) => (bool) ($w?->delivered ?? false)],
            ['label' => 'Done', 'weight' => 2, 'done' => fn ($w) => (bool) ($w?->completed ?? false)],
        ];

        if (! $workflow) return ['percent' => 0, 'current_label' => 'Not Started'];

        $totalWeight = collect($steps)->sum('weight');
        $completedWeight = collect($steps)->sum(fn($step) => $step['done']($workflow) ? $step['weight'] : 0);

        $percent = min(100, round(($completedWeight / $totalWeight) * 100));
        $currentStep = collect($steps)->first(fn($step) => ! $step['done']($workflow));

        return [
            'percent' => $percent,
            'current_label' => $percent >= 100 ? 'Done' : ($currentStep['label'] ?? 'Done'),
        ];
    }

    /**
     * Display the specified resource.
     */
    /**
     * Display the specified resource.
     */
    public function show(string $id, string $tab = 'overview')
    {        
        // 1. Sesuaikan Eager Load
        $jobTicket = JobTicket::with([
            'customer', // Tambahkan .user agar relasi email customer terbaca
            'companyProfile',
            'invoices.payments', 
            'quotations.items',
            'defectHistories', // Pastikan defectHistories di-load agar tidak N+1 query
            'workflowHistory.user',
            
            // Relasi yang tetap di Pesanan
            'pesanans.designs' => fn($q) => $q->latest(),
            'pesanans.orderSpecification',
            'pesanans.samples' => fn($q) => $q->with(['invoice.payments', 'media', 'delivery'])->latest(),
            'pesanans.purchasing' => fn($q) => $q->with('supplier', 'materialReceiving.checkedBy')->latest(),
            
            // PERUBAHAN UTAMA: productionRuns sekarang langsung menempel di pesanans
            'pesanans.productionRuns.processes.qcCheckedBy',
            'pesanans.productionRuns.suratJalan',
            'suratJalans.items',
            
            'pesanans.attachment',
            'pesanans.workflowStatus',
            'pesanans.sizeBreakdowns',
            'pesanans.manufacturingSpecs.vendor',
            'pesanans.materialSpecs.supplier',
            'pesanans.product',
        ])->findOrFail($id);

        $customerName = $jobTicket->customer_nama_snapshot ?: $jobTicket->customer?->nama;
        $customerCompany = $jobTicket->customer_perusahaan_snapshot ?: $jobTicket->customer?->nama_perusahaan;
        $availableDraftQuotations = Quotation::query()
            ->with('items')
            ->whereNull('job_ticket_id')
            ->where('status', 'draft')
            ->get()
            ->filter(function ($quotation) use ($jobTicket, $customerName, $customerCompany) {
                if ($quotation->customer_id && $jobTicket->customer_id) {
                    return (int) $quotation->customer_id === (int) $jobTicket->customer_id;
                }

                $quotationCompany = mb_strtolower(trim((string) $quotation->customer_company_snapshot));
                $jobCompany = mb_strtolower(trim((string) $customerCompany));
                if ($quotationCompany !== '' && $jobCompany !== '') {
                    return $quotationCompany === $jobCompany;
                }

                return mb_strtolower(trim((string) $quotation->customer_name_snapshot))
                    === mb_strtolower(trim((string) $customerName));
            })
            ->map(fn ($quotation) => [
                'id' => $quotation->id,
                'quotation_number' => $quotation->quotation_number,
                'customer_id' => $quotation->customer_id,
                'customer_name_snapshot' => $quotation->customer_name_snapshot,
                'customer_company_snapshot' => $quotation->customer_company_snapshot,
                'grand_total' => (float) $quotation->grand_total,
                'dp_percentage' => (float) ($quotation->dp_percentage ?? 50.00),
                'items' => $quotation->items->map(fn ($item) => [
                    'id' => $item->id,
                    'pesanan_id' => $item->pesanan_id,
                    'item_name' => $item->item_name,
                    'quantity' => (int) $item->quantity,
                    'sample_quantity' => (int) $item->sample_quantity,
                    'sample_price_per_pcs' => (float) $item->sample_price_per_pcs,
                    'price_per_pcs' => (float) $item->price_per_pcs,
                ])->values()->all(),
            ])
            ->values()
            ->all();

        // 2. Fungsi Mapper untuk Production Run
        $mapRun = function ($run) {
            if (! $run) return null;
            return [
                'id' => $run->id,
                'pesanan_id' => $run->pesanan_id, // Identitas bahwa run ini milik pesanan tertentu
                'type' => $run->type,
                'quantity' => $run->quantity,
                'status' => $run->status,
                'packing_completed' => $run->packing_completed,
                'packing_notes' => $run->packing_notes,
                'customer_review_note' => $run->customer_review_note,
                'courier_name' => $run->courier_name,
                'tracking_number' => $run->tracking_number,
                'tracking_url' => $run->tracking_url,
                'delivery_note' => $run->delivery_note,
                'delivered_at' => $run->delivered_at,
                'approved_at' => $run->approved_at,
                'surat_jalan_id' => $run->suratJalan?->id,
                'surat_jalan_number' => $run->suratJalan?->surat_jalan_number,
                'surat_jalan_url' => route('production-runs.surat-jalan.print', $run->id),
                'processes' => $run->processes->sortBy('sequence')->values()->map(fn ($process) => [
                    'id' => $process->id,
                    'work_name' => $process->work_name,
                    'worker_qty' => $process->worker_qty,
                    'sequence' => $process->sequence,
                    'status' => $process->status,
                    'quantity' => $process->quantity,
                    'started_at' => $process->started_at?->format('Y-m-d H:i:s'),
                    'completed_at' => $process->completed_at?->format('Y-m-d H:i:s'),
                    'qc_checked_at' => $process->qc_checked_at?->format('Y-m-d H:i:s'),
                    'qc_checked_by' => $process->qcCheckedBy?->name,
                    'qc_status' => $process->qc_status,
                    'checked_qty' => $process->checked_qty,
                    'passed_qty' => $process->passed_qty,
                    'defect_qty' => $process->defect_qty,
                    'qc_notes' => $process->qc_notes,
                    'qc_logs' => $process->qcLogs?->values()->map(fn ($log) => [
                        'checked_qty' => $log->checked_qty,
                        'passed_qty' => $log->passed_qty,
                        'defect_qty' => $log->defect_qty,
                        'defect_reason' => $log->defect_reason,
                        'corrective_action' => $log->corrective_action,
                        'qc_type' => $log->qc_type,
                        'checked_by' => $log->checked_by ? User::find($log->checked_by)?->toArray() : null,
                    ])
                ])->toArray(),
            ];
        };

        // 3. Memetakan struktur Data Job Ticket
        $mapped = [
            'id' => $jobTicket->id,
            'no_job_ticket' => $jobTicket->no_job_ticket,
            'customer_id' => $jobTicket->customer_id,
            'company_profile_id' => $jobTicket->company_profile_id,
            'customer' => [
                'id' => $jobTicket->customer_id,
                'name' => $jobTicket->customer?->nama ?? $jobTicket->customer_nama_snapshot,
                'company' => $jobTicket->customer?->nama_perusahaan ?? $jobTicket->customer_perusahaan_snapshot,
                'email' => $jobTicket->customer?->user?->email,
                'phone' => $jobTicket->customer?->no_hp,
                'address' => $jobTicket->customer?->alamat_detail,
            ],
            'company_profile' => [
                'id' => $jobTicket->company_profile_id,
                'company_name' => $jobTicket->companyProfile?->company_name,
                'company_type' => str_replace('_', ' ' , $jobTicket->companyProfile?->company_type),
                'bank_type' => $jobTicket->companyProfile?->bank_type,
                'account_number' => $jobTicket->companyProfile?->account_number,
                'tax_percentage' => $jobTicket->companyProfile?->tax_percentage,
                'address' => $jobTicket->companyProfile?->address,
            ],

            'sales_name' => $jobTicket->sales_name,
            'deadline' => $jobTicket->deadline,
            'customer_notes' => $jobTicket->customer_notes,
            'status' => $jobTicket->status,
            'created_at' => $jobTicket->created_at,

            // INVOICES - Level Global di Job Ticket
            'invoices' => $jobTicket->invoices->map(fn ($inv) => [
                'id' => $inv->id,
                'no_invoice' => $inv->no_invoice,
                'kategori_invoice' => $inv->kategori_invoice,
                'total_tagihan' => (float) $inv->total_tagihan,
                'dp_percentage' => (float) ($inv->dp_percentage ?? 50.00),
                'status_tagihan' => $inv->status_tagihan ?? 'unpaid',
                'tgl_jatuh_tempo' => $inv->tgl_jatuh_tempo,
                'title' => $inv->no_invoice ?? $inv->kategori_invoice,
                'amount' => (float) $inv->total_tagihan,
                'status' => $inv->status_tagihan ?? 'unpaid',
                'due_date' => $inv->tgl_jatuh_tempo,
                'customer_po_number' => $inv->customer_po_number ?? $jobTicket->customer_po_number,
                'notes' => $inv->notes,
                'payments' => $inv->payments->toArray(),
            ])->toArray(),

            // QUOTATIONS - Level Global di Job Ticket
            'quotations' => $jobTicket->quotations->sortByDesc('id')->values()->map(fn ($q) => [
                'id' => $q->id,
                'quotation_number' => $q->quotation_number,
                'source_type' => $q->source_type,
                'created_at' => $q->created_at,
                'status' => $q->status,
                'grand_total' => (float) $q->grand_total,
                'dp_percentage' => (float) ($q->dp_percentage ?? 50.00),
                'valid_until' => $q->valid_until,
                'sample_qty' => $q->sample_qty,
                'job_ticket_id' => $q->job_ticket_id,
                'customer_id' => $q->customer_id,
                'company_profile_id' => $q->company_profile_id,
                'customer_name_snapshot' => $q->customer_name_snapshot,
                'customer_company_snapshot' => $q->customer_company_snapshot,
                'customer_phone_snapshot' => $q->customer_phone_snapshot,
                'customer_address_snapshot' => $q->customer_address_snapshot,
                'payment_terms' => $q->payment_terms,
                'delivery_terms' => $q->delivery_terms,
                'notes' => $q->notes,
                'subtotal' => (float) $q->subtotal,
                'tax' => (float) $q->tax,
                'delivery_cost' => (float) $q->delivery_cost,
                'items' => $q->items->map(fn ($item) => [
                    'id' => $item->id,
                    'pesanan_id' => $item->pesanan_id,
                    'item_name' => $item->item_name,
                    'quantity' => $item->quantity,
                    'sample_quantity' => (int) $item->sample_quantity,
                    'sample_price_per_pcs' => (float) $item->sample_price_per_pcs,
                    'price_per_pcs' => (float) $item->price_per_pcs,
                    'subtotal' => (float) $item->subtotal,
                ])->toArray(),
            ])->toArray(),
            'available_draft_quotations' => $availableDraftQuotations,
            'available_company_profiles' => CompanyProfile::query()
                ->orderBy('company_name')
                ->get(['id', 'company_name', 'company_type', 'tax_percentage'])
                ->map(fn ($profile) => [
                    'id' => $profile->id,
                    'name' => $profile->company_name,
                    'type' => $profile->company_type,
                    'tax_percentage' => (float) $profile->tax_percentage,
                ])
                ->all(),

            'workflow_histories' => $jobTicket->workflowHistory
                ->sortByDesc('created_at')
                ->map(fn ($h) => [
                    'id' => $h->id,
                    'actor' => $h->user?->name ?? 'System',
                    'action' => $h->action,
                    'note' => $h->notes,
                    'created_at' => optional($h->created_at)->format('Y-m-d H:i:s'),
                ])
                ->values()
                ->toArray(),

            // MELENGKAPI DEFECT HISTORIES
            'defect_histories' => $jobTicket->defectHistories->map(fn ($d) => [
                'id' => $d->id,
                'pesanan_id' => $d->pesanan_id,
                'production_run_process_id' => $d->production_run_process_id,
                'defect_qty' => $d->defect_qty,
                'defect_reason' => $d->defect_reason,
                'corrective_action' => $d->corrective_action,
                'created_at' => optional($d->created_at)->format('Y-m-d H:i:s'),
            ])->toArray(),
            
            // ORDERS (Pesanans)
            'orders' => $jobTicket->pesanans->map(function($pesanan) use ($mapRun) {
                
                // PENCARIAN PRODUCTION RUN SEKARANG BERADA DI DALAM LOOP PESANAN
                $sampleRun = $pesanan->productionRuns?->where('type', 'sample')->sortByDesc('id')->first();
                $productionRun = $pesanan->productionRuns?->where('type', 'production')->sortByDesc('id')->first();

                return [
                    'id' => $pesanan->id,
                    'product_name' => $pesanan->produk,
                    'requested_product_name' => $pesanan->requested_product_name,
                    'quantity' => $pesanan->q,
                    'sample_qty' => $pesanan->sample_qty,
                    'price_per_piece' => (float) $pesanan->harga_jual_per_pcs,
                    'sample_price_per_piece' => (float) $pesanan->harga_sample_per_pcs,
                    'estimated_hpp_per_piece' => (float) $pesanan->estimasi_hpp_per_pcs,
                    'status' => $pesanan->status_divisi,
                    
                    // PEMETAAN RUN KHUSUS UNTUK PESANAN INI
                    'sample_run' => $mapRun($sampleRun),
                    'production_run' => $mapRun($productionRun),
                    
                    'product' => $pesanan->product ? [
                        'id' => $pesanan->product->id,
                        'name' => $pesanan->product->name,
                        'category' => $pesanan->product->category,
                    ] : null,

                    'size_breakdowns' => $pesanan->sizeBreakdowns->map(fn ($row) => [
                        'id' => $row->id,
                        'color' => $row->color,
                        'size_label' => $row->size_label,
                        'fabric_spec' => $row->fabric_spec,
                        'qty' => $row->qty,
                    ])->toArray(),

                    'workflow_status' => $pesanan->workflowStatus?->toArray() ?? [],
                    'productionProgress' => $pesanan->productionProgress?->toArray() ?? null,

                    'specs' => $pesanan->orderSpecification?->map(fn ($s) => [
                        'id' => $s->id,
                        'jenis_spesifikasi' => $s->jenis_spesifikasi,
                        'value' => $s->value,
                    ])->toArray(),

                    'designs' => $pesanan->designs->map(fn ($d) => [
                        'id' => $d->id,
                        'file_path' => $d->file_path,
                        'note' => $d->revision_note,
                        'status' => $d->status,
                        'revision_note' => $d->revision_note,
                        'customer_revision_note' => $d->customer_revision_note,
                        'designer_revision_note' => $d->designer_revision_note,
                        'approved' => (bool) $d->approved_at,
                        'created_at' => $d->uploaded_at,
                    ])->toArray(),

                    'samples' => $pesanan->samples?->toArray() ?? [],

                    'purchasings' => $pesanan->purchasing->map(function ($p) use ($pesanan) {

                        $sampleQty = (float) $pesanan->sample_qty;
                        $productionQty = (float) $pesanan->q;
                        $totalQty = $sampleQty + $productionQty;

                        $sampleRequiredQty = 0;
                        $productionRequiredQty = 0;

                        if ($p->purchase_scope === 'sample') {
                            $sampleRequiredQty = (float) $p->required_qty;
                        }

                        elseif ($p->purchase_scope === 'production') {
                            $productionRequiredQty = (float) $p->required_qty;
                        }

                        elseif ($p->purchase_scope === 'sample_revision') {
                            $sampleRequiredQty = (float) $p->required_qty;
                        }

                        elseif ($p->purchase_scope === 'sample_and_production') {

                            if ($totalQty > 0) {

                                $sampleRequiredQty =
                                    round(((float)$p->required_qty) * ($sampleQty / $totalQty), 4);

                                $productionRequiredQty =
                                    round(((float)$p->required_qty) * ($productionQty / $totalQty), 4);
                            }
                        }

                        return [
                            'id' => $p->id,
                            'pesanan_material_spec_id' => $p->pesanan_material_spec_id,
                            'supplier' => $p->supplier ? ['nama' => $p->supplier->nama_perusahaan] : null,
                            'item' => $p->item_bahan,
                            'status' => $p->status,
                            'qty_bahan' => $p->qty_bahan,
                            'required_qty' => (float) $p->required_qty,
                            'sample_required_qty' => $sampleRequiredQty,
                            'production_required_qty' => $productionRequiredQty,
                            'sample_received_qty' => min(
                                $p->received_qty,
                                $sampleRequiredQty
                            ),
                            'production_received_qty' => min(
                                max($p->received_qty - $sampleRequiredQty, 0),
                                $productionRequiredQty
                            ),
                            'purchase_qty' => $p->purchase_qty,
                            'stock_qty' => $p->stock_qty,
                            'leftover_qty' => $p->leftover_qty,
                            'unit' => $p->satuan,
                            'harga_satuan' => $p->harga_satuan,
                            'total_harga' => $p->total_harga,
                            'purchase_scope' => $p->purchase_scope,
                            'production_ordered_at' => $p->production_ordered_at,
                            'production_ordered_by' => $p->production_ordered_by,
                            'remaining_qty' => $p->remaining_qty,
                            'receiving_status' => $p->receiving_status,
                            'material_receivings' => $p->materialReceiving?->toArray() ?? [],
                        ];
                    })->toArray(),

                    'material_specs' => $pesanan->materialSpecs->map(fn ($spec) => [
                        'id' => $spec->id,
                        'type' => $spec->type,
                        'material_name' => $spec->material_name_snapshot,
                        'material_name_snapshot' => $spec->material_name_snapshot,
                        'color' => $spec->color,
                        'usage' => $spec->usage,
                        'unit' => $spec->unit,
                        'supplier' => $spec->supplier?->nama_perusahaan,
                        'supplier_id' => $spec->supplier?->id,
                        'harga_ecer' => $spec->harga_ecer,
                        'harga_roll' => $spec->harga_roll,
                        'price_type' => $spec->price_type,
                        'cost_per_pcs' => $spec->cost_per_pcs,
                    ])->toArray(),

                    'manufacturing_specs' => $pesanan->manufacturingSpecs->map(fn ($spec) => [
                        'id' => $spec->id,
                        'work_name' => $spec->work_name_snapshot,
                        'work_name_snapshot' => $spec->work_name_snapshot,
                        'usage' => $spec->usage,
                        'unit' => $spec->unit,
                        'usage_note' => $spec->usage_note,
                        'min_estimate' => $spec->min_estimate,
                        'max_estimate' => $spec->max_estimate,
                        'sort_order' => $spec->sort_order,
                        'vendor' => $spec->vendor?->nama_perusahaan,
                        'vendor_id' => $spec->vendor?->id,
                        'cost_per_pcs' => $spec->cost_per_pcs,
                    ])->toArray(),

                    'attachments' => $pesanan->attachment?->toArray() ?? [],
                ];
            })->toArray(),
        ];

        $productOption = Product::where('is_active', true)->get()->map(fn ($p) => [
            'id' => $p->id,
            'name' => $p->name,
            'category' => $p->category,
        ]);

        $suppliers = Supplier::all();

        $colors = DefaultSizeBreakdown::query()
            ->select('id', 'label')
            ->where('type', 'color')
            ->get();

        $units = DefaultSizeBreakdown::query()
            ->select('id', 'label')
            ->where('type', 'unit')
            ->get();

        return Inertia::render('admin/job-tickets/Show', [
            'jobTicket' => $mapped,
            'suppliers' => $suppliers,
            'productOptions' => $productOption,
            'companyProfile' => CompanyProfile::all(),
            'colors' => $colors,
            'units' => $units,
        ]);
    }

    /**
     * Update status divisi tingkat Global Job Ticket
     */
    public function updateStatus(Request $request, string $id)
    {
        $request->validate([
            'status_divisi' => [
                'required',
                'in:Penawaran,Quote,Sample,Blanks,CSA,Finance,Produksi,Pelunasan,Done,Cancel'
            ]
        ]);

        $jobTicket = JobTicket::findOrFail($id);

        $jobTicket->update([
            'status' => $request->status_divisi,
        ]);

        return back()->with('success', 'Status Job Ticket berhasil diperbarui.');
    }

    public function edit(string $id)
    {
        return redirect()->route('order-entry.edit', $id);
    }

    public function update(Request $request, string $id)
    {
        // Logika update ditangani oleh OrderEntryController
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        $user = Auth::user();

        if (! $user || ! $user->hasRole(['Owner', 'owner'])) {
            abort(403, 'Hanya Owner yang memiliki izin untuk menghapus Purchase Order.');
        }

        $jobTicket = JobTicket::findOrFail($id);

        DB::transaction(function () use ($jobTicket) {
            // Hapus quotation yang terhubung dengan Job Ticket ini
            $jobTicket->quotations()->delete();

            // Hapus Job Ticket (beserta seluruh relasi child-nya di DB via cascade)
            $jobTicket->delete();
        });
        
        return back()->with('success', 'Job Ticket beserta seluruh datanya berhasil dihapus.');
    }
}