<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\DefaultSizeBreakdown;
use App\Models\JobTicket;
use App\Models\Pesanan;
use App\Models\User;
use App\Models\CompanyProfile;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Rule;

class OrderEntryController extends Controller
{
    /**
     * Rules Validation (Mendukung Multiple Orders)
     */
    private function orderEntryRules(): array
    {
        return [
            'no_job_ticket' => ['required', 'string', 'max:100'],
            'customer_id' => ['nullable', 'exists:customers,id'],
            'company_profile_id' => ['nullable', 'exists:company_profiles,id'],
            'new_customer_name' => ['nullable', 'string', 'max:255'],
            'new_customer_company' => ['nullable', 'string', 'max:255'],
            'new_customer_email' => ['nullable', 'email', 'max:255'],
            'new_customer_phone' => ['nullable', 'string', 'max:50'],
            'new_customer_address' => ['nullable', 'string'],
            'deadline' => ['required', 'date'],
            'customer_notes' => ['nullable', 'string'],
            'sales_name' => ['nullable', 'string'],

            // Validasi Array Multiple Orders
            'orders' => ['required', 'array', 'min:1'],
            'orders.*.id' => ['nullable', 'exists:pesanan,id'],
            'orders.*.requested_product_name' => ['required', 'string', 'max:255'],
            'orders.*.q' => ['required', 'integer', 'min:1'],
            'orders.*.product_id' => [
                'nullable',
                'integer',
            ],
            'orders.*.sync_article' => ['nullable', 'boolean'],
            
            // Validasi Size Breakdown per Order
            'orders.*.size_breakdowns' => ['nullable', 'array'],
            'orders.*.size_breakdowns.*.color' => ['nullable', 'string', 'max:100'],
            'orders.*.size_breakdowns.*.fabric_spec' => ['nullable', 'string', 'max:50'],
            'orders.*.size_breakdowns.*.size_label' => ['nullable', 'string', 'max:50'],
            'orders.*.size_breakdowns.*.qty' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * Custom Data Validation Logic
     */
    private function validateOrderEntryData(array $validated): void
    {
        if (empty($validated['customer_id']) && empty($validated['new_customer_name'])) {
            throw ValidationException::withMessages([
                'customer_id' => 'Pilih customer atau buat customer baru.',
            ]);
        }

        $seenProductNames = [];

        foreach ($validated['orders'] as $index => $order) {
            $productId = !empty($order['product_id']) ? (int) $order['product_id'] : null;

            if (!empty($order['sync_article'])) {
                if (empty($productId)) {
                    throw ValidationException::withMessages([
                        "orders.{$index}.product_id" => 'Pilih artikel master untuk sinkronisasi BOM.',
                    ]);
                }

                $product = Product::find($productId);
                if (!$product) {
                    throw ValidationException::withMessages([
                        "orders.{$index}.product_id" => "Artikel master pada pesanan ke-".($index + 1)." tidak ditemukan di database sehingga tidak dapat disinkronkan.",
                    ]);
                }

                if (!$product->is_active) {
                    throw ValidationException::withMessages([
                        "orders.{$index}.product_id" => "Artikel master '{$product->name}' sedang nonaktif sehingga BOM tidak dapat disinkronkan.",
                    ]);
                }

                if (!$product->is_pattern_available) {
                    throw ValidationException::withMessages([
                        "orders.{$index}.product_id" => "Artikel master '{$product->name}' belum memiliki pola (pattern) untuk sinkronisasi BOM.",
                    ]);
                }
            } else {
                // Jika sync_article TIDAK dicentang:
                // Izinkan product_id kosong atau produk yang valid.
                // Jika product_id tidak ditemukan di tabel products (orphan/deleted),
                // tetap izinkan JIKA ini adalah pesanan lama yang memang sudah memiliki product_id tersebut.
                if ($productId) {
                    $product = Product::find($productId);
                    if (!$product) {
                        $isExistingLegacy = false;
                        if (!empty($order['id'])) {
                            $existingPesanan = Pesanan::find($order['id']);
                            if ($existingPesanan && (int) $existingPesanan->product_id === $productId) {
                                $isExistingLegacy = true;
                            }
                        }

                        if (!$isExistingLegacy) {
                            throw ValidationException::withMessages([
                                "orders.{$index}.product_id" => 'Artikel master yang dipilih tidak ditemukan.',
                            ]);
                        }
                    }
                }
            }

            $normalizedProductName = mb_strtolower(trim((string) ($order['requested_product_name'] ?? '')));

            if ($normalizedProductName !== '' && isset($seenProductNames[$normalizedProductName])) {
                throw ValidationException::withMessages([
                    "orders.{$index}.requested_product_name" => "Nama produk pada pesanan ke-".($index + 1)." harus unik dan tidak boleh sama dengan pesanan lain.",
                ]);
            }

            if ($normalizedProductName !== '') {
                $seenProductNames[$normalizedProductName] = true;
            }

            if (!empty($order['size_breakdowns'])) {
                $totalSizeQty = collect($order['size_breakdowns'])->sum(fn ($row) => (int) ($row['qty'] ?? 0));

                $isSizeEmpty = count($order['size_breakdowns']) === 1
                    && empty($order['size_breakdowns'][0]['color'])
                    && empty($order['size_breakdowns'][0]['size_label'])
                    && empty($order['size_breakdowns'][0]['fabric_spec']);

                if (!$isSizeEmpty && $totalSizeQty !== (int) $order['q']) {
                    throw ValidationException::withMessages([
                        "orders.{$index}.size_breakdowns" => "Total size breakdown pada pesanan ke-".($index + 1)." harus sama dengan quantity order.",
                    ]);
                }
            }
        }
    }

    private function defaultSizeBreakdownOptions(): array
    {
        $grouped = DefaultSizeBreakdown::query()
            ->select('type', 'label')
            ->orderBy('sequence', 'asc')
            ->get()
            ->groupBy('type');

        return [
            'color' => $grouped->get('color', collect())->pluck('label')->values()->all(),
            'fabric' => $grouped->get('fabric', collect())->pluck('label')->values()->all(),
            'size' => $grouped->get('size', collect())->pluck('label')->values()->all(),
        ];
    }

    private function articleOptions(?JobTicket $jobTicket = null): array
    {
        $products = Product::query()
            ->where('is_active', true)
            // ->where('is_pattern_available', true)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn ($product) => [
                'id' => $product->id,
                'name' => $product->name,
            ]);

        // Jika sedang edit JobTicket, sertakan juga produk lama yang mungkin sudah nonaktif atau terhapus
        if ($jobTicket) {
            $existingProductIds = $products->pluck('id')->all();

            foreach ($jobTicket->pesanans as $pesanan) {
                if ($pesanan->product_id && !in_array((int) $pesanan->product_id, $existingProductIds, true)) {
                    if ($pesanan->product) {
                        $products->push([
                            'id' => $pesanan->product->id,
                            'name' => "{$pesanan->product->name} (Nonaktif)",
                        ]);
                    } else {
                        $products->push([
                            'id' => (int) $pesanan->product_id,
                            'name' => "ID #{$pesanan->product_id} (Master Produk Terhapus / Tidak Ditemukan)",
                        ]);
                    }
                    $existingProductIds[] = (int) $pesanan->product_id;
                }
            }
        }

        return $products->values()->all();
    }

    private function applyArticleSelection(Pesanan $pesanan, array $orderData): void
    {
        $productId = array_key_exists('product_id', $orderData)
            ? ($orderData['product_id'] ? (int) $orderData['product_id'] : null)
            : $pesanan->product_id;
        $productChanged = (int) ($pesanan->product_id ?? 0) !== (int) ($productId ?? 0);

        if (empty($orderData['sync_article'])) {
            if ($productChanged) {
                $pesanan->update([
                    'product_id' => $productId,
                    'article_synced_at' => null,
                    'article_synced_by' => null,
                ]);

                $pesanan->workflowStatus()->updateOrCreate(
                    ['pesanan_id' => $pesanan->id],
                    ['article_synced' => false]
                );
            }

            return;
        }

        $product = Product::query()
            ->where('is_active', true)
            ->where('is_pattern_available', true)
            ->findOrFail($productId);

        app(\App\Services\ArticleSyncService::class)->sync($pesanan, $product);

        $pesanan->jobTicket->workflowHistory()->create([
            'step' => 'design',
            'action' => 'sync_article_from_order_entry',
            'user_id' => Auth::id(),
            'notes' => "Artikel master {$product->name} disinkronkan ke BOM pesanan {$pesanan->produk} dari Order Entry.",
        ]);
    }

    private function resolveCustomer(array $validated): Customer
    {
        if (!empty($validated['customer_id'])) {
            return Customer::findOrFail($validated['customer_id']);
        }

        $user = null;
        if (!empty($validated['new_customer_email'])) {
            $user = User::firstOrCreate(
                ['email' => $validated['new_customer_email']],
                ['name' => $validated['new_customer_name'], 'password' => bcrypt('password')]
            );
            if (!$user->hasRole('Customer')) {
                $user->assignRole('Customer');
            }
        }

        return Customer::create([
            'user_id' => $user?->id,
            'nama' => $validated['new_customer_name'],
            'nama_perusahaan' => $validated['new_customer_company'] ?? $validated['new_customer_name'],
            'email' => $validated['new_customer_email'] ?? null,
            'no_hp' => $validated['new_customer_phone'] ?? null,
            'alamat' => $validated['new_customer_address'] ?? null,
        ]);
    }

    public function index()
    {
        $lastJobTicket = JobTicket::latest('id')->first()?->no_job_ticket;
        $nextJobTicket = $lastJobTicket ? $this->generateNextJobTicket($lastJobTicket) : "VL-".date('Y')."-001";

        $customers = Customer::all()->map(fn ($customer) => [
            'id' => $customer->id,
            'name' => $customer->nama,
            'company_name' => $customer->nama_perusahaan ?? '',
        ]);

        $companyProfiles = CompanyProfile::all()->map(fn ($company) => [
            'id' => $company->id,
            'name' => $company->company_name,
            'type' => $company->company_type,
        ]);

        return Inertia::render('admin/order-entry/Index', [
            'nextJobTicket' => $nextJobTicket,
            'customers' => $customers,
            'companyProfiles' => $companyProfiles,
            'products' => $this->articleOptions(),
            'customer' => Auth::user()->customer,
            'defaultSizeBreakdowns' => $this->defaultSizeBreakdownOptions(),
        ]);
    }

    private function generateNextJobTicket(string $lastJobTicket)
    {
        $parts = explode('-', $lastJobTicket);
        if (count($parts) !== 3) return "VL-".date('Y')."-001";

        return sprintf("%s-%s-%03d", $parts[0], $parts[1], (int)$parts[2] + 1);
    }

    /**
     * Store (Membuat 1 JobTicket dengan multiple Pesanan)
     */
    public function store(Request $request)
    {
        $validated = $request->validate($this->orderEntryRules());
        $this->validateOrderEntryData($validated);

        $jobTicket = DB::transaction(function () use ($validated) {
            $customer = $this->resolveCustomer($validated);

            // 1. Buat Purchase Order
            $jobTicket = JobTicket::create([
                'no_job_ticket' => $validated['no_job_ticket'],
                'date' => now(),
                'customer_id' => $customer->id,
                'company_profile_id' => $validated['company_profile_id'],
                'customer_nama_snapshot' => $customer->nama,
                'customer_perusahaan_snapshot' => $customer->nama_perusahaan,
                'deadline' => $validated['deadline'],
                'customer_notes' => $validated['customer_notes'] ?? null,
                'sales_name' => $validated['sales_name'] ?? null,
                'status' => 'Order Entry',
                'created_by' => Auth::id(),
            ]);

            // 2. Looping Pembuatan Pesanan
            foreach ($validated['orders'] as $orderData) {
                $pesanan = $jobTicket->pesanans()->create([
                    'produk' => $orderData['requested_product_name'],
                    'requested_product_name' => $orderData['requested_product_name'],
                    'q' => $orderData['q'],
                    'deadline' => $validated['deadline'],
                ]);

                // Sync Size Breakdowns
                if (!empty($orderData['size_breakdowns'])) {
                    foreach ($orderData['size_breakdowns'] as $row) {
                        if(!empty($row['color']) || !empty($row['size_label']) || !empty($row['fabric_spec'])) {
                            $pesanan->sizeBreakdowns()->create([
                                'color' => $row['color'] ?? null,
                                'size_label' => $row['size_label'] ?? null,
                                'fabric_spec' => $row['fabric_spec'] ?? null,
                                'qty' => (int) ($row['qty'] ?? 0),
                            ]);
                        }
                    }
                }

                // Default Workflow Status
                $pesanan->workflowStatus()->create([
                    'order_entry' => true,
                    'design_uploaded' => false,
                    'design_approved' => false,
                ]);
                $pesanan->productionProgress()->create([]);
                $this->applyArticleSelection($pesanan, $orderData);
                $pesanan->jobTicket->workflowHistory()->create([
                    'step' => 'order_entry',
                    'action' => 'created',
                    'user_id' => Auth::id(),
                    'notes' => "Pesanan {$pesanan->produk} masuk dalam Purchase Order.",
                ]);
            }

            return $jobTicket;
        });

        return redirect()->route('purchase-orders.show', $jobTicket->id)->with('success', 'Purchase Order berhasil dibuat.');
    }

    /**
     * Edit
     */
    public function edit(string $id)
    {
        $jobTicket = JobTicket::with(['customer', 'pesanans.sizeBreakdowns', 'pesanans.workflowStatus', 'pesanans.product', 'companyProfile'])->findOrFail($id);

        $customers = Customer::orderBy('nama')->get()->map(fn ($customer) => [
            'id' => $customer->id,
            'name' => $customer->nama_perusahaan ? "{$customer->nama} — {$customer->nama_perusahaan}" : $customer->nama,
        ]);

        $companyProfiles = CompanyProfile::all()->map(fn ($company) => [
            'id' => $company->id,
            'name' => $company->company_name,
            'type' => $company->company_type,
        ]);

        $mappedOrders = $jobTicket->pesanans->map(function ($pesanan) {
            $isInvalidProduct = false;
            $invalidProductReason = null;

            if ($pesanan->product_id) {
                if (!$pesanan->product) {
                    $isInvalidProduct = true;
                    $invalidProductReason = "Master produk (ID #{$pesanan->product_id}) telah dihapus dari database master.";
                } elseif (!$pesanan->product->is_active) {
                    $isInvalidProduct = true;
                    $invalidProductReason = "Master produk '{$pesanan->product->name}' saat ini berstatus nonaktif.";
                }
            }

            return [
                'id' => $pesanan->id,
                'workflowStatus' => $pesanan->workflowStatus?->toArray() ?? [],
                'requested_product_name' => $pesanan->requested_product_name ?: $pesanan->produk,
                'product_id' => $pesanan->product_id ? (string) $pesanan->product_id : '',
                'product_is_invalid' => $isInvalidProduct,
                'product_invalid_reason' => $invalidProductReason,
                'sync_article' => false,
                'q' => (int) $pesanan->q,
                'size_breakdowns' => $pesanan->sizeBreakdowns->isEmpty() 
                    ? [['color' => '', 'size_label' => '', 'qty' => 1]] 
                    : $pesanan->sizeBreakdowns->map(fn($row) => [
                        'color' => $row->color ?? '',
                        'fabric_spec' => $row->fabric_spec ?? '',
                        'size_label' => $row->size_label ?? '',
                        'qty' => (int) $row->qty,
                    ])->values()
            ];
        });

        return Inertia::render('admin/order-entry/Index', [
            'nextJobTicket' => null,
            'customers' => $customers,
            'companyProfiles' => $companyProfiles,
            'products' => $this->articleOptions($jobTicket),
            'defaultSizeBreakdowns' => $this->defaultSizeBreakdownOptions(),
            'editingJobTicket' => [
                'id' => $jobTicket->id,
                'no_job_ticket' => $jobTicket->no_job_ticket,
                'customer_id' => $jobTicket->customer_id,
                'company_profile_id' => $jobTicket->company_profile_id,
                'deadline' => $jobTicket->deadline,
                'customer_notes' => $jobTicket->customer_notes,
                'sales_name' => $jobTicket->sales_name,
                'orders' => $mappedOrders,
            ],
        ]);
    }

    /**
     * Update 
     */
    public function update(Request $request, string $id)
    {
        $jobTicket = JobTicket::findOrFail($id);


        $validated = $request->validate($this->orderEntryRules());
        $this->validateOrderEntryData($validated);

        DB::transaction(function () use ($jobTicket, $validated) {
            $customer = $this->resolveCustomer($validated);

            $jobTicket->update([
                'customer_id' => $customer->id,
                'company_profile_id' => $validated['company_profile_id'],
                'customer_nama_snapshot' => $customer->nama,
                'customer_perusahaan_snapshot' => $customer->nama_perusahaan,
                'deadline' => $validated['deadline'],
                'customer_notes' => $validated['customer_notes'] ?? null,
                'sales_name' => $validated['sales_name'] ?? null,
            ]);

            // Sync Orders (Delete yang tidak ada, Update yang ada, Create yang baru)
            $existingOrderIds = $jobTicket->pesanans()->pluck('id')->toArray();
            $payloadOrderIds = collect($validated['orders'])->pluck('id')->filter()->toArray();

            $pesananToDelete = array_diff($existingOrderIds, $payloadOrderIds);
            Pesanan::whereIn('id', $pesananToDelete)->delete(); // Pastikan ada trigger cascadeOnDelete

            foreach ($validated['orders'] as $orderData) {
                if (isset($orderData['id']) && in_array($orderData['id'], $existingOrderIds)) {
                    $pesanan = Pesanan::find($orderData['id']);
                    $pesanan->update([
                        'produk' => $orderData['requested_product_name'],
                        'requested_product_name' => $orderData['requested_product_name'],
                        'q' => $orderData['q'],
                        'deadline' => $validated['deadline'],
                    ]);
                } else {
                    $pesanan = $jobTicket->pesanans()->create([
                        'produk' => $orderData['requested_product_name'],
                        'requested_product_name' => $orderData['requested_product_name'],
                        'q' => $orderData['q'],
                        'deadline' => $validated['deadline'],
                    ]);
                    
                    // Inisialisasi default progress untuk pesanan baru
                    $pesanan->workflowStatus()->create(['order_entry' => true]);
                    $pesanan->productionProgress()->create([]);
                    $pesanan->jobTicket->workflowHistory()->create([
                        'step' => 'order_entry', 'action' => 'created', 'user_id' => Auth::id(), 'notes' => 'Pesanan ditambahkan susulan.'
                    ]);
                }

                // Sync Size Breakdown
                $pesanan->sizeBreakdowns()->delete();
                if (!empty($orderData['size_breakdowns'])) {
                    foreach ($orderData['size_breakdowns'] as $row) {
                        if(!empty($row['color']) || !empty($row['size_label']) || !empty($row['fabric_spec'])) {
                            $pesanan->sizeBreakdowns()->create([
                                'color' => $row['color'] ?? null,
                                'size_label' => $row['size_label'] ?? null,
                                'fabric_spec' => $row['fabric_spec'] ?? null,
                                'qty' => (int) ($row['qty'] ?? 0),
                            ]);
                        }
                    }
                }

                $this->applyArticleSelection($pesanan, $orderData);
            }
        });

        return redirect()->route('purchase-orders.show', $jobTicket->id)->with('success', 'Purchase Order berhasil diperbarui.');
    }

    public function destroy(string $id)
    {
        $user = Auth::user();

        if (! $user || ! $user->hasRole(['Owner', 'owner'])) {
            abort(403, 'Hanya Owner yang memiliki izin untuk menghapus Purchase Order.');
        }

        $jobTicket = JobTicket::findOrFail($id);

        DB::transaction(function () use ($jobTicket) {
            $jobTicket->quotations()->delete();
            $jobTicket->delete();
        });

        return redirect()->route('purchase-orders.index')->with('success', 'Purchase Order berhasil dihapus.');
    }
}