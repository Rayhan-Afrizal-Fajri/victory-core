<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\JobTicket;
use App\Models\User;
use App\Notifications\SystemNotification;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use InvalidArgumentException;
use RuntimeException;

class InvoiceService
{
    public const TYPE_SAMPLE = 'SAMPLE';

    public const TYPE_PROD = 'PROD';

    public function generate(string $type, ?DateTimeInterface $date = null): string
    {
        [$prefix, $nextNumber] = $this->resolveNextSequence($type, $date);

        return $this->formatNumber($prefix, $nextNumber);
    }

    public function createWithGeneratedNumber(
        string $type,
        callable $creator,
        ?DateTimeInterface $date = null,
        int $maxAttempts = 20
    ): mixed {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException("Jumlah percobaan maksimal harus >= 1, diterima: {$maxAttempts}.");
        }

        [$prefix, $nextNumber] = $this->resolveNextSequence($type, $date);

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $invoiceNumber = $this->formatNumber($prefix, $nextNumber + $attempt);

            try {
                return DB::transaction(static fn () => $creator($invoiceNumber));
            } catch (QueryException $e) {
                if ($this->isDuplicateInvoiceNumberException($e) && $attempt < $maxAttempts - 1) {
                    continue;
                }

                throw $e;
            }
        }

        throw new RuntimeException('Gagal menghasilkan nomor invoice unik setelah batas percobaan.');
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function resolveNextSequence(string $type, ?DateTimeInterface $date = null): array
    {
        $normalizedType = $this->normalizeType($type);
        $targetDate = $date !== null
            ? Carbon::instance($date)->copy()->timezone(config('app.timezone'))
            : now();
        $yearMonth = $targetDate->format('Y/m');
        $prefix = "INV/{$normalizedType}/{$yearMonth}/";

        $existingNumbers = Invoice::query()
            ->where('no_invoice', 'like', $prefix.'%')
            ->pluck('no_invoice');

        $maxNumber = 0;
        $prefixLength = strlen($prefix);

        foreach ($existingNumbers as $invoiceNumber) {
            if (! is_string($invoiceNumber) || strncasecmp($invoiceNumber, $prefix, $prefixLength) !== 0) {
                continue;
            }

            $suffix = substr($invoiceNumber, $prefixLength);

            if ($suffix !== '' && ctype_digit($suffix)) {
                $maxNumber = max($maxNumber, (int) $suffix);
            }
        }

        return [$prefix, $maxNumber + 1];
    }

    private function formatNumber(string $prefix, int $sequence): string
    {
        return $prefix.str_pad((string) $sequence, 4, '0', STR_PAD_LEFT);
    }

    private function isDuplicateInvoiceNumberException(QueryException $e): bool
    {
        $errorInfo = $e->errorInfo ?? [];
        $sqlState = (string) ($errorInfo[0] ?? $e->getCode());
        $driverCode = isset($errorInfo[1]) ? (int) $errorInfo[1] : null;
        $rawMessage = is_string($errorInfo[2] ?? null) && $errorInfo[2] !== ''
            ? $errorInfo[2]
            : $e->getMessage();
        $message = strtolower($rawMessage);

        if (
            str_contains($message, 'not null')
            || str_contains($message, 'cannot be null')
            || str_contains($message, 'foreign key')
            || str_contains($message, 'check constraint')
        ) {
            return false;
        }

        if (! str_contains($message, 'no_invoice')) {
            return false;
        }

        if ($sqlState === '23505') {
            return true;
        }

        $hasDuplicateKeyword = str_contains($message, 'duplicate') || str_contains($message, 'unique');

        return $sqlState === '23000' && ($driverCode === 1062 || $hasDuplicateKeyword);
    }

    private function normalizeType(string $type): string
    {
        $normalized = strtoupper(trim($type));

        return match ($normalized) {
            'SAMPLE', 'INV-SAMPLE', 'INV/SAMPLE' => self::TYPE_SAMPLE,
            'PROD', 'PRODUCTION', 'PRODUKSI', 'DP_PRODUKSI', 'INV-PROD', 'INV/PROD' => self::TYPE_PROD,
            default => throw new InvalidArgumentException("Tipe invoice tidak valid: '{$type}'."),
        };
    }

    public function recalculateStatus(Invoice $invoice): Invoice
    {
        $totalPaid = $invoice->payments()
            ->where('status', 'verified')
            ->sum('jumlah_bayar');

        if ($totalPaid <= 0) {
            $status = 'unpaid';
        } elseif ($totalPaid < $invoice->total_tagihan) {
            $status = 'partially_paid';
        } else {
            $status = 'paid';
            
        }

        $invoice->update([
            'status_tagihan' => $status,
        ]);

        return $invoice->refresh();
    }

    public function ensureProductionInvoice(JobTicket $jobTicket): void
    {
        $jobTicket->loadMissing([
            'pesanans.workflowStatus',
            'pesanans.purchasing',
            'quotations',
            'invoices',
        ]);

        // Sudah pernah dibuat?
        if (
            $jobTicket->invoices()
                ->whereIn('kategori_invoice', ['dp_produksi', 'production', 'produksi'])
                ->whereNotIn('status_tagihan', ['cancelled', 'Cancelled'])
                ->exists()
        ) {
            return;
        }

        $this->createProductionInvoice($jobTicket);
    }

    public function createProductionInvoice(JobTicket $jobTicket): ?Invoice
    {
        // Cek apakah invoice produksi sudah dibuat sebelumnya
        $exists = $jobTicket->invoices()
            ->whereIn('kategori_invoice', ['dp_produksi', 'production', 'produksi'])
            ->whereNotIn('status_tagihan', ['cancelled', 'Cancelled'])
            ->exists();

        if ($exists) {
            return null;
        }

        $invoice = DB::transaction(function () use ($jobTicket) {
            // 1. Ambil data grand total dan persiapkan data item
            $approvedQuotation = $jobTicket->quotations()
                ->where('status', 'approved')
                ->latest('id')
                ->first();
            $grandTotal = 0;
            $deliveryCost = (float) ($approvedQuotation?->delivery_cost ?? 0);
            $dpPercentage = (float) ($approvedQuotation?->dp_percentage ?? 50.00);
            $invoiceItems = [];

            // dd($jobTicket->pesanans, $approvedQuotation);

            if ($approvedQuotation) {
                // Jika pakai quotation, ambil totalnya
                $grandTotal = (float) $approvedQuotation->grand_total;
                
                // Asumsi: jika ada quotation, kita buatkan item per pesanan yang ada di quotation
                foreach ($jobTicket->pesanans as $pesanan) {
                    $price = (float) ($pesanan->harga_jual_per_pcs ?? 0);
                    $qty = (int) ($pesanan->q ?? 0);
                    
                    if ($qty > 0) {
                        $invoiceItems[] = [
                            'pesanan_id' => $pesanan->id,
                            'item_name' => $pesanan->requested_product_name ?? $pesanan->produk,
                            'quantity' => $qty,
                            'price_per_pcs' => $price,
                            'subtotal' => $price * $qty,
                        ];
                    }
                }
            } else {
                // Fallback kalkulasi manual
                foreach ($jobTicket->pesanans as $pesanan) {
                    $price = (float) ($pesanan->harga_jual_per_pcs ?? $pesanan->price_per_piece ?? 0);
                    $qty = (int) ($pesanan->quantity ?: $pesanan->q ?: 0);
                    $subtotal = $price * $qty;
                    
                    $grandTotal += $subtotal;

                    if ($qty > 0) {
                        $invoiceItems[] = [
                            'pesanan_id' => $pesanan->id,
                            'item_name' => $pesanan->requested_product_name ?? $pesanan->product_name,
                            'quantity' => $qty,
                            'price_per_pcs' => $price,
                            'subtotal' => $subtotal,
                        ];
                    }
                }
            }

            // dd($invoiceItems);

            // 2. Create the invoice
            $invoice = $this->createWithGeneratedNumber(
                self::TYPE_PROD,
                fn (string $noInvoice) => $jobTicket->invoices()->create([
                    'no_invoice' => $noInvoice,
                    'kategori_invoice' => 'produksi',
                    'total_tagihan' => $grandTotal,
                    'dp_percentage' => $dpPercentage,
                    'delivery_cost' => $deliveryCost,
                    'status_tagihan' => 'unpaid',
                    'tgl_jatuh_tempo' => now()->addDays(7)->toDateString(),
                ])
            );

            // 3. Create invoice items (Snapshot harga saat invoice dibuat)
            foreach ($invoiceItems as $item) {
                $invoice->items()->create($item);
            }

            // 4. Update workflow_status untuk setiap pesanan
            foreach ($jobTicket->pesanans as $pesanan) {
                $pesanan->workflowStatus()->updateOrCreate(
                    ['pesanan_id' => $pesanan->id],
                    [
                        'production_invoice_created' => true,
                        'production_dp_paid' => $dpPercentage <= 0,
                        'final_payment_paid' => false,
                    ]
                );
            }

            if ($dpPercentage <= 0) {
                $jobTicket->workflowHistory()->create([
                    'step' => 'finance',
                    'action' => 'production_dp_skipped',
                    'user_id' => Auth::id() ?? $jobTicket->created_by,
                    'notes' => 'Invoice produksi dibuat tanpa DP (0%). Otomatis langsung masuk tahap pelunasan 100%.',
                ]);
            }

            return $invoice;
        }, 3);

        $usersToNotify = User::permission('invoices.pay')->get();
        if ($usersToNotify->isNotEmpty()) {
            Notification::send($usersToNotify, new SystemNotification(
                'Invoice Produksi telah dibuat',
                "Invoice Produksi telah dibuat, lakukan pembayaran.",
                "/purchase-orders/{$jobTicket->id}?tab=invoices",
                'info'
            ));
        }

        try {
            app(\App\Services\Accounting\AccountingSyncService::class)->syncInvoice($invoice);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning("Auto-journal invoice #{$invoice->id} gagal: " . $e->getMessage());
        }

        return $invoice;
    }
}