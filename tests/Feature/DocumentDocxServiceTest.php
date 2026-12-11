<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\JobTicket;
use App\Models\Pesanan;
use App\Models\PesananSizeBreakdown;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SuratJalan;
use App\Models\SuratJalanItem;
use App\Models\User;
use App\Services\Export\DocumentDocxService;
use DOMDocument;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use ZipArchive;

class DocumentDocxServiceTest extends TestCase
{
    private User $user;

    private CompanyProfile $companyProfile;

    private Customer $customer;

    private JobTicket $jobTicket;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        $mysqlOnlyMigrations = [
            '2026_09_26_075216_modify_quotations_table.php',
            '2026_10_03_000002_backfill_existing_quotation_snapshots.php',
            '2026_10_12_000001_update_job_ticket_id_cascade_on_quotations_table.php',
        ];

        $files = glob(database_path('migrations/*.php')) ?: [];
        sort($files);

        foreach ($files as $file) {
            $basename = basename($file);
            if (in_array($basename, $mysqlOnlyMigrations, true)) {
                if ($basename === '2026_09_26_075216_modify_quotations_table.php' && Schema::hasTable('quotations')) {
                    Schema::table('quotations', function (Blueprint $table) {
                        $table->unsignedBigInteger('job_ticket_id')->nullable()->change();
                    });
                }

                continue;
            }

            Artisan::call('migrate', ['--path' => 'database/migrations/' . $basename]);
        }

        $this->user = User::factory()->create(['is_active' => true]);

        $this->companyProfile = CompanyProfile::create([
            'company_name' => 'PT Victory & Partners <ID>',
            'company_type' => 'pkp',
            'bank_type' => 'BCA',
            'tax_percentage' => 11,
            'account_number' => '1234567890',
            'account_name' => 'PT Victory & Partners',
            'address' => "Head Office:\nJl. Raya & Industri No. 1\n\nBranch Office:\nJl. Bali No. 2",
            'swift_code' => 'CENAIDJA',
        ]);

        $this->customer = Customer::create([
            'nama' => 'Budi & Co',
            'nama_perusahaan' => 'CV Maju & Jaya <2026>',
            'kontak' => '081234567890',
            'alamat_detail' => 'Jl. Merdeka & Damai',
        ]);

        $this->jobTicket = JobTicket::create([
            'no_job_ticket' => 'JT-DOCX-001',
            'date' => now()->toDateString(),
            'deadline' => now()->addDays(14)->toDateString(),
            'customer_id' => $this->customer->id,
            'company_profile_id' => $this->companyProfile->id,
            'customer_nama_snapshot' => $this->customer->nama,
            'customer_perusahaan_snapshot' => $this->customer->nama_perusahaan,
            'status' => 'Invoice',
            'created_by' => $this->user->id,
        ]);
    }

    public function test_generated_invoice_docx_contains_valid_escaped_xml(): void
    {
        $pesanan = Pesanan::create([
            'job_ticket_id' => $this->jobTicket->id,
            'produk' => 'Kaos & Sablon',
            'requested_product_name' => 'Kaos & Sablon',
            'q' => 10,
            'qs' => 10,
        ]);

        $invoice = Invoice::create([
            'job_ticket_id' => $this->jobTicket->id,
            'no_invoice' => 'SAMPLE/2026/10/0011',
            'kategori_invoice' => 'production',
            'total_tagihan' => 1500000,
            'delivery_cost' => 0,
            'status_tagihan' => 'unpaid',
            'tgl_jatuh_tempo' => now()->addDays(30)->toDateString(),
            'notes' => 'Syarat & ketentuan <khusus>',
            'created_by' => $this->user->id,
        ]);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'pesanan_id' => $pesanan->id,
            'item_name' => 'Art: T-Shirt & Hoodie',
            'quantity' => 10,
            'price_per_pcs' => 150000,
            'subtotal' => 1500000,
        ]);

        $invoice->load([
            'jobTicket.customer',
            'jobTicket.companyProfile',
            'jobTicket.quotations',
            'jobTicket.latestSuratJalan',
            'items.pesanan.sizeBreakdowns',
            'payments',
        ]);

        $filePath = app(DocumentDocxService::class)->generateInvoiceDocx($invoice);

        try {
            $documentXml = $this->assertDocxArchiveIsWellFormed($filePath);
            $this->assertStringContainsString('Syarat &amp; ketentuan &lt;khusus&gt;', $documentXml);
            $this->assertStringContainsString('No Invoice', $documentXml);
            $this->assertStringContainsString('Tgl. Jatuh Tempo', $documentXml);
            $this->assertStringContainsString('Pajak PPN (11%)', $documentXml);
            $this->assertStringContainsString('Branch Office:', $documentXml);
            $this->assertStringNotContainsString("Head Office:\nJl. Raya", $documentXml);

            // Verify proportional logo sizing (width:height ~= 2040:297 = 6.87, not stretched 140:38)
            $this->assertMatchesRegularExpression('/width:210pt;\s*height:30\.57pt;/', $documentXml);
        } finally {
            @unlink($filePath);
        }
    }

    public function test_generated_quotation_and_surat_jalan_docx_contain_valid_escaped_xml(): void
    {
        $quotation = Quotation::create([
            'job_ticket_id' => $this->jobTicket->id,
            'customer_id' => $this->customer->id,
            'company_profile_id' => $this->companyProfile->id,
            'quotation_number' => 'QUO/2026/10/0011',
            'status' => 'approved',
            'subtotal' => 500000,
            'tax' => 0,
            'delivery_cost' => 0,
            'grand_total' => 500000,
            'payment_terms' => 'DP 50% & Pelunasan',
            'delivery_terms' => 'Kirim via JNE & Cargo',
            'notes' => 'Catatan & info <penting>',
            'created_by' => $this->user->id,
        ]);

        QuotationItem::create([
            'quotation_id' => $quotation->id,
            'item_name' => 'Polo & Bordir',
            'fabric' => 'Lacoste & Cotton',
            'print_method' => 'Bordir & DTF',
            'quantity' => 5,
            'price_per_pcs' => 100000,
            'subtotal' => 500000,
        ]);

        $quotation->load(['jobTicket.customer', 'jobTicket.companyProfile', 'customer', 'companyProfile', 'items']);

        $suratJalan = SuratJalan::create([
            'job_ticket_id' => $this->jobTicket->id,
            'company_profile_id' => $this->companyProfile->id,
            'customer_id' => $this->customer->id,
            'surat_jalan_number' => 'SJ/2026/10/0011',
            'delivery_date' => now()->toDateString(),
            'customer_name_snapshot' => 'Budi & Co',
            'customer_company_snapshot' => 'CV Maju & Jaya',
            'customer_address_snapshot' => 'Jl. Merdeka & Damai',
            'customer_phone_snapshot' => '081234567890',
            'courier_name' => 'Kurir A & B',
            'created_by' => $this->user->id,
        ]);

        SuratJalanItem::create([
            'surat_jalan_id' => $suratJalan->id,
            'product_name' => 'Kaos & Jaket',
            'description' => 'Size M & L <Packing Dus>',
            'quantity' => 5,
        ]);

        $suratJalan->load(['items', 'companyProfile', 'customer', 'jobTicket']);

        $service = app(DocumentDocxService::class);
        $quotationPath = $service->generateQuotationDocx($quotation);
        $suratJalanPath = $service->generateSuratJalanDocx($suratJalan);

        try {
            $quotationXml = $this->assertDocxArchiveIsWellFormed($quotationPath);
            $this->assertStringContainsString('PENAWARAN', $quotationXml);
            $this->assertStringContainsString('Tgl. Jatuh Tempo', $quotationXml);
            $this->assertStringContainsString('DP 50% &amp; Pelunasan', $quotationXml);

            $suratJalanXml = $this->assertDocxArchiveIsWellFormed($suratJalanPath);
            $this->assertStringContainsString('Kaos &amp; Jaket', $suratJalanXml);
            $this->assertStringContainsString('Size M &amp; L &lt;Packing Dus&gt;', $suratJalanXml);
            $this->assertStringContainsString('Total Kuantitas', $suratJalanXml);
            $this->assertStringContainsString('Menyatakan bahwa barang yang diterima :', $suratJalanXml);
        } finally {
            @unlink($quotationPath);
            @unlink($suratJalanPath);
        }
    }

    public function test_quotation_and_invoice_documents_render_order_entry_breakdown_without_bom(): void
    {
        $pesanan = Pesanan::create([
            'job_ticket_id' => $this->jobTicket->id,
            'produk' => 'T-Shirt Custom',
            'requested_product_name' => 'T-Shirt Custom',
            'q' => 45,
            'qs' => 45,
        ]);

        PesananSizeBreakdown::create([
            'pesanan_id' => $pesanan->id,
            'color' => 'Hitam',
            'fabric_spec' => 'Cotton Combed 24s',
            'size_label' => 'L',
            'qty' => 30,
        ]);

        PesananSizeBreakdown::create([
            'pesanan_id' => $pesanan->id,
            'color' => 'Navy',
            'fabric_spec' => null,
            'size_label' => 'All Size',
            'qty' => 15,
        ]);

        $quotation = Quotation::create([
            'job_ticket_id' => $this->jobTicket->id,
            'customer_id' => $this->customer->id,
            'company_profile_id' => $this->companyProfile->id,
            'quotation_number' => 'QUO/2026/12/0099',
            'status' => 'approved',
            'subtotal' => 4500000,
            'tax' => 0,
            'delivery_cost' => 0,
            'grand_total' => 4500000,
            'created_by' => $this->user->id,
        ]);

        QuotationItem::create([
            'quotation_id' => $quotation->id,
            'pesanan_id' => $pesanan->id,
            'item_name' => 'Art: T-Shirt Custom',
            'fabric' => 'BOM Bahan Rahasia',
            'print_method' => 'BOM Sablon Rahasia',
            'quantity' => 45,
            'price_per_pcs' => 100000,
            'subtotal' => 4500000,
        ]);

        $quotation->load(['jobTicket.customer', 'jobTicket.companyProfile', 'customer', 'companyProfile', 'items.pesanan.sizeBreakdowns', 'quotationNotes']);

        $invoice = Invoice::create([
            'job_ticket_id' => $this->jobTicket->id,
            'no_invoice' => 'INV/PROD/2026/12/0099',
            'kategori_invoice' => 'produksi',
            'total_tagihan' => 4500000,
            'delivery_cost' => 0,
            'status_tagihan' => 'unpaid',
            'tgl_jatuh_tempo' => now()->addDays(14)->toDateString(),
            'created_by' => $this->user->id,
        ]);

        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'pesanan_id' => $pesanan->id,
            'item_name' => 'Art: T-Shirt Custom',
            'quantity' => 45,
            'price_per_pcs' => 100000,
            'subtotal' => 4500000,
        ]);

        $invoice->load(['jobTicket.customer', 'jobTicket.companyProfile', 'jobTicket.quotations.companyProfile', 'jobTicket.latestSuratJalan', 'items.pesanan.sizeBreakdowns', 'payments']);

        $service = app(DocumentDocxService::class);
        $quotationDocx = $service->generateQuotationDocx($quotation);
        $invoiceDocx = $service->generateInvoiceDocx($invoice);

        try {
            $quotationXml = $this->assertDocxArchiveIsWellFormed($quotationDocx);
            $this->assertStringContainsString('Hitam - Cotton Combed 24s - L: 30pcs', $quotationXml);
            $this->assertStringContainsString('Navy - All Size: 15pcs', $quotationXml);
            $this->assertStringNotContainsString('BOM Bahan Rahasia', $quotationXml);
            $this->assertStringNotContainsString('BOM Sablon Rahasia', $quotationXml);
            $this->assertStringNotContainsString('Bahan:', $quotationXml);
            $this->assertStringNotContainsString('Metode:', $quotationXml);

            $invoiceXml = $this->assertDocxArchiveIsWellFormed($invoiceDocx);
            $this->assertStringContainsString('Hitam - Cotton Combed 24s - L: 30pcs', $invoiceXml);
            $this->assertStringContainsString('Navy - All Size: 15pcs', $invoiceXml);
            $this->assertStringNotContainsString('()', $invoiceXml);
        } finally {
            @unlink($quotationDocx);
            @unlink($invoiceDocx);
        }

        $quotationHtml = view('pdf.quotations.show', [
            'quotation' => $quotation,
            'jobTicket' => $this->jobTicket,
            'customer' => $this->customer,
            'companyProfile' => $this->companyProfile,
            'customerName' => $this->customer->nama,
            'customerCompany' => $this->customer->nama_perusahaan,
            'customerPhone' => $this->customer->no_hp,
            'customerAddress' => $this->customer->alamat_detail,
            'owner' => null,
        ])->render();

        $this->assertStringContainsString('Hitam - Cotton Combed 24s - L: 30pcs', $quotationHtml);
        $this->assertStringContainsString('Navy - All Size: 15pcs', $quotationHtml);
        $this->assertStringNotContainsString('BOM Bahan Rahasia', $quotationHtml);
        $this->assertStringNotContainsString('BOM Sablon Rahasia', $quotationHtml);
        $this->assertStringNotContainsString('Bahan:', $quotationHtml);
        $this->assertStringNotContainsString('Metode:', $quotationHtml);

        $invoiceHtml = view('pdf.invoices.show', [
            'invoice' => $invoice,
            'company' => $this->companyProfile,
            'companyProfile' => $this->companyProfile,
            'isPkp' => false,
            'taxPercentage' => 0,
            'documentTax' => 0,
            'documentSubtotal' => 4500000,
            'fullSubtotal' => 4500000,
            'items' => $invoice->items,
            'customer' => $this->customer,
            'payments' => $invoice->payments,
            'documentTitle' => null,
            'documentTotal' => 4500000,
            'documentDeliveryCost' => 0,
            'documentPaid' => 0,
            'documentRemaining' => 4500000,
            'documentStatus' => 'unpaid',
            'documentTotalLabel' => 'Total Amount',
            'owner' => null,
            'quotationNumber' => $quotation->quotation_number,
            'customerPoNumber' => null,
            'suratJalanNumber' => null,
            'invoiceNotes' => null,
            'stamp' => null,
        ])->render();

        $this->assertStringContainsString('Hitam - Cotton Combed 24s - L: 30pcs', $invoiceHtml);
        $this->assertStringContainsString('Navy - All Size: 15pcs', $invoiceHtml);
        $this->assertStringNotContainsString('()', $invoiceHtml);
    }

    public function test_documents_use_document_settings_for_signer_signature_and_stamp(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        // File nyasar di folder lama tidak boleh dipakai.
        $disk->put('signatures/stray.png', 'x');
        $disk->put('stamps/stray.png', 'x');

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $disk->put('document-settings/signatures/ttd.png', $png);
        $disk->put('document-settings/stamps/cap.png', $png);
        \App\Models\CompanyDocumentSetting::create([
            'signer_name' => 'Nama Penandatangan Uji',
            'signer_title' => 'Direktur Uji',
            'signature_path' => 'document-settings/signatures/ttd.png',
            'stamp_path' => 'document-settings/stamps/cap.png',
        ]);

        $suratJalan = SuratJalan::create([
            'job_ticket_id' => $this->jobTicket->id,
            'company_profile_id' => $this->companyProfile->id,
            'customer_id' => $this->customer->id,
            'surat_jalan_number' => 'SJ/2026/10/0099',
            'delivery_date' => now()->toDateString(),
            'customer_name_snapshot' => 'Budi',
            'created_by' => $this->user->id,
        ]);
        SuratJalanItem::create(['surat_jalan_id' => $suratJalan->id, 'product_name' => 'Kaos', 'quantity' => 1]);
        $suratJalan->load(['items', 'companyProfile', 'customer', 'jobTicket']);

        $quotation = Quotation::create([
            'job_ticket_id' => $this->jobTicket->id,
            'customer_id' => $this->customer->id,
            'company_profile_id' => $this->companyProfile->id,
            'quotation_number' => 'QUO/2026/10/0099',
            'status' => 'approved',
            'subtotal' => 100,
            'tax' => 0,
            'delivery_cost' => 0,
            'grand_total' => 100,
            'created_by' => $this->user->id,
        ]);
        $quotation->load(['jobTicket.customer', 'jobTicket.companyProfile', 'customer', 'companyProfile', 'items']);

        $signatory = \App\Services\Documents\DocumentSignatory::forCompany($this->companyProfile);

        $quotationHtml = view('pdf.quotations.show', [
            'quotation' => $quotation,
            'jobTicket' => $this->jobTicket,
            'customer' => $this->customer,
            'companyProfile' => $this->companyProfile,
            'customerName' => 'Budi',
            'customerCompany' => null,
            'customerPhone' => null,
            'customerAddress' => null,
            'signatory' => $signatory,
        ])->render();
        $this->assertStringContainsString('Nama Penandatangan Uji', $quotationHtml);
        $this->assertStringContainsString('Direktur Uji', $quotationHtml);
        $this->assertStringContainsString($signatory['signature_abs_path'], $quotationHtml);
        $this->assertStringContainsString($signatory['stamp_abs_path'], $quotationHtml);
        $this->assertStringNotContainsString('stray.png', $quotationHtml);

        // Render PDF sungguhan (dompdf) untuk memastikan gambar & CSS tidak merusak output.
        $pdf = \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.surat-jalan.show', [
            'suratJalan' => $suratJalan,
            'companyProfile' => $this->companyProfile,
            'signatory' => $signatory,
        ])->setPaper('a4', 'portrait')->output();
        $this->assertStringStartsWith('%PDF', $pdf);

        $docxService = app(DocumentDocxService::class);
        $quotationDocx = $docxService->generateQuotationDocx($quotation);
        $sjDocx = $docxService->generateSuratJalanDocx($suratJalan);
        try {
            $this->assertStringContainsString('Nama Penandatangan Uji', $this->assertDocxArchiveIsWellFormed($quotationDocx));
            $this->assertStringContainsString('Direktur Uji', $this->assertDocxArchiveIsWellFormed($quotationDocx));
            $zip = new ZipArchive();
            $zip->open($sjDocx);
            $images = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                if (str_starts_with((string) $zip->getNameIndex($i), 'word/media/')) {
                    $images[] = $zip->getFromIndex($i);
                }
            }
            $zip->close();
            $this->assertContains($png, $images, 'TTD dari pengaturan dokumen harus masuk DOCX.');
            $this->assertNotContains('x', $images, 'File acak di folder signatures tidak boleh dipakai.');
        } finally {
            @unlink($quotationDocx);
            @unlink($sjDocx);
        }
    }
    /**
     * @return array{0: Invoice, 1: Quotation, 2: SuratJalan}
     */
    private function makeDocsForStampTest(): array
    {
        $invoice = Invoice::create([
            'job_ticket_id' => $this->jobTicket->id, 'no_invoice' => 'STAMP/2026/10/0001', 'kategori_invoice' => 'production',
            'total_tagihan' => 100, 'delivery_cost' => 0, 'status_tagihan' => 'unpaid',
            'tgl_jatuh_tempo' => now()->addDays(30)->toDateString(), 'created_by' => $this->user->id,
        ]);
        $invoice->load(['jobTicket.customer', 'jobTicket.companyProfile', 'items']);

        $quotation = Quotation::create([
            'job_ticket_id' => $this->jobTicket->id, 'customer_id' => $this->customer->id,
            'company_profile_id' => $this->companyProfile->id, 'quotation_number' => 'QUO/2026/10/0098',
            'status' => 'approved', 'subtotal' => 100, 'tax' => 0, 'delivery_cost' => 0, 'grand_total' => 100,
            'created_by' => $this->user->id,
        ]);
        $quotation->load(['jobTicket.customer', 'jobTicket.companyProfile', 'customer', 'companyProfile', 'items']);

        $suratJalan = SuratJalan::create([
            'job_ticket_id' => $this->jobTicket->id, 'company_profile_id' => $this->companyProfile->id,
            'customer_id' => $this->customer->id, 'surat_jalan_number' => 'SJ/2026/10/0098',
            'delivery_date' => now()->toDateString(), 'customer_name_snapshot' => 'Budi', 'created_by' => $this->user->id,
        ]);
        SuratJalanItem::create(['surat_jalan_id' => $suratJalan->id, 'product_name' => 'Kaos', 'quantity' => 1]);
        $suratJalan->load(['items', 'companyProfile', 'customer', 'jobTicket']);

        return [$invoice, $quotation, $suratJalan];
    }

    /**
     * @return list<string>
     */
    private function docxMedia(string $path): array
    {
        $zip = new ZipArchive();
        $zip->open($path);
        $images = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (str_starts_with((string) $zip->getNameIndex($i), 'word/media/')) {
                $images[] = $zip->getFromIndex($i);
            }
        }
        $zip->close();

        return $images;
    }

    public function test_docx_renders_stamp_only_when_available_and_surat_jalan_uses_signer_with_fallback(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        $disk = \Illuminate\Support\Facades\Storage::disk('public');
        $sig = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $stamp = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $this->assertNotSame($sig, $stamp);
        $disk->put('document-settings/signatures/ttd.png', $sig);
        $disk->put('document-settings/stamps/cap.png', $stamp);
        $setting = \App\Models\CompanyDocumentSetting::create([
            'signature_path' => 'document-settings/signatures/ttd.png',
            'stamp_path' => 'document-settings/stamps/cap.png',
        ]);

        [$invoice, $quotation, $suratJalan] = $this->makeDocsForStampTest();
        $service = app(DocumentDocxService::class);
        $generate = fn () => [
            'invoice' => $service->generateInvoiceDocx($invoice),
            'quotation' => $service->generateQuotationDocx($quotation),
            'sj' => $service->generateSuratJalanDocx($suratJalan),
        ];

        // 1) Dengan cap, tanpa nama penandatangan: cap + TTD masuk, SJ fallback VictoryLabs.
        $files = $generate();
        try {
            foreach ($files as $key => $file) {
                $media = $this->docxMedia($file);
                $this->assertContains($stamp, $media, "Cap harus masuk DOCX {$key}.");
                $this->assertContains($sig, $media, "TTD harus tetap masuk DOCX {$key}.");
            }
            $this->assertStringContainsString('VictoryLabs', $this->assertDocxArchiveIsWellFormed($files['sj']));
        } finally {
            array_map('unlink', $files);
        }

        // 2) Dengan nama + jabatan: SJ memakai penandatangan, bukan VictoryLabs.
        $setting->update(['signer_name' => 'Nama SJ Uji', 'signer_title' => 'Jabatan SJ Uji']);
        $files = $generate();
        try {
            $xml = $this->assertDocxArchiveIsWellFormed($files['sj']);
            $this->assertStringContainsString('Nama SJ Uji', $xml);
            $this->assertStringContainsString('Jabatan SJ Uji', $xml);
            $this->assertStringNotContainsString('VictoryLabs', $xml);
        } finally {
            array_map('unlink', $files);
        }

        // 3) hide_stamp: tidak ada gambar cap, TTD tetap.
        \App\Models\CompanyDocumentSetting::create(['company_profile_id' => $this->companyProfile->id, 'hide_stamp' => true]);
        $files = $generate();
        try {
            foreach ($files as $key => $file) {
                $media = $this->docxMedia($file);
                $this->assertNotContains($stamp, $media, "Cap tidak boleh masuk DOCX {$key}.");
                $this->assertContains($sig, $media);
            }
        } finally {
            array_map('unlink', $files);
        }

        // 4) Tanpa cap sama sekali (stamp_path kosong): tidak ada cap.
        \App\Models\CompanyDocumentSetting::where('company_profile_id', $this->companyProfile->id)->delete();
        $setting->update(['stamp_path' => null]);
        $files = $generate();
        try {
            foreach ($files as $key => $file) {
                $this->assertNotContains($stamp, $this->docxMedia($file), "Cap tidak boleh ada di DOCX {$key}.");
            }
        } finally {
            array_map('unlink', $files);
        }
    }

    private function assertDocxArchiveIsWellFormed(string $filePath): string
    {
        $this->assertFileExists($filePath);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($filePath) === true, 'Generated .docx must be a valid zip archive.');

        $documentXml = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (! is_string($name)) {
                continue;
            }
            if (str_ends_with($name, '.xml') || str_ends_with($name, '.rels')) {
                $content = $zip->getFromIndex($i);
                $this->assertIsString($content);

                $dom = new DOMDocument();
                $loaded = @$dom->loadXML($content);
                $this->assertTrue($loaded, "XML entry [{$name}] inside .docx must be well-formed.");

                if ($name === 'word/document.xml') {
                    $documentXml = $content;
                }
            }
        }

        $zip->close();
        $this->assertNotSame('', $documentXml);

        return $documentXml;
    }
}
