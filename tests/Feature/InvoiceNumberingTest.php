<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\ProductionRunController;
use App\Http\Controllers\Admin\ProfitLossReportController;
use App\Http\Controllers\Admin\QuotationController;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\JobTicket;
use App\Models\Payment;
use App\Models\Pesanan;
use App\Models\User;
use App\Services\InvoiceService;
use App\Support\DocumentFilename;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use PDOException;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class InvoiceNumberingTest extends TestCase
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

            Artisan::call('migrate', ['--path' => 'database/migrations/'.$basename]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['quotation.generate', 'quotation.approve', 'invoices.pay', 'purchasings.mark_ordered', 'purchasings.generate'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $this->user = User::factory()->create(['is_active' => true]);
        $this->user->givePermissionTo(['quotation.generate', 'quotation.approve', 'invoices.pay']);

        $this->companyProfile = CompanyProfile::create([
            'company_name' => 'PT Victory Test',
            'company_type' => 'non_pkp',
            'bank_type' => 'BCA',
            'tax_percentage' => 0,
            'account_number' => '1234567890',
            'account_name' => 'PT Victory Test',
            'address' => 'Jakarta',
            'swift_code' => 'CENAIDJA',
        ]);

        $this->customer = Customer::create([
            'nama' => 'Budi',
            'nama_perusahaan' => 'PT Customer Test',
            'no_hp' => '08123456789',
            'alamat_detail' => 'Bandung',
        ]);

        $this->jobTicket = JobTicket::create([
            'no_job_ticket' => 'JT-INV-TEST-001',
            'date' => '2026-12-02',
            'deadline' => '2026-12-20',
            'customer_id' => $this->customer->id,
            'company_profile_id' => $this->companyProfile->id,
            'status' => 'Quotation',
            'created_by' => $this->user->id,
        ]);
    }

    public function test_it_generates_standardized_monthly_numbers_separately_per_type(): void
    {
        $service = app(InvoiceService::class);
        $december = CarbonImmutable::create(2026, 12, 2);

        $firstSample = $service->generate(InvoiceService::TYPE_SAMPLE, $december);
        $this->assertSame('INV/SAMPLE/2026/12/0001', $firstSample);
        $this->createInvoiceRecord($firstSample, 'sample');

        $secondSample = $service->generate(InvoiceService::TYPE_SAMPLE, $december);
        $this->assertSame('INV/SAMPLE/2026/12/0002', $secondSample);

        $firstProd = $service->generate(InvoiceService::TYPE_PROD, $december);
        $this->assertSame('INV/PROD/2026/12/0001', $firstProd);
        $this->createInvoiceRecord($firstProd, 'produksi');

        $secondProd = $service->generate(InvoiceService::TYPE_PROD, $december);
        $this->assertSame('INV/PROD/2026/12/0002', $secondProd);
    }

    public function test_it_normalizes_type_aliases_and_rejects_invalid_types(): void
    {
        $service = app(InvoiceService::class);
        $date = CarbonImmutable::create(2026, 12, 2);

        foreach (['sample', 'SAMPLE', 'INV-SAMPLE', 'INV/SAMPLE', '  sample  '] as $alias) {
            $this->assertSame('INV/SAMPLE/2026/12/0001', $service->generate($alias, $date));
        }

        foreach (['prod', 'PROD', 'production', 'produksi', 'dp_produksi', 'INV-PROD', 'INV/PROD', '  prod '] as $alias) {
            $this->assertSame('INV/PROD/2026/12/0001', $service->generate($alias, $date));
        }

        foreach (['', '   ', 'INV', 'other', 'QUO'] as $invalid) {
            try {
                $service->generate($invalid, $date);
                $this->fail("Expected InvalidArgumentException for type [{$invalid}].");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_it_resets_counter_each_month_and_year(): void
    {
        $service = app(InvoiceService::class);

        $this->createInvoiceRecord('INV/PROD/2026/11/0015', 'produksi');

        $this->assertSame('INV/PROD/2026/11/0016', $service->generate(InvoiceService::TYPE_PROD, CarbonImmutable::create(2026, 11, 30)));
        $this->assertSame('INV/PROD/2026/12/0001', $service->generate(InvoiceService::TYPE_PROD, CarbonImmutable::create(2026, 12, 1)));
        $this->assertSame('INV/PROD/2027/01/0001', $service->generate(InvoiceService::TYPE_PROD, CarbonImmutable::create(2027, 1, 1)));
    }

    public function test_it_ignores_legacy_formats_and_counts_cancelled_invoices(): void
    {
        $service = app(InvoiceService::class);
        $date = CarbonImmutable::create(2026, 12, 2);

        $this->createInvoiceRecord('SAMPLE/2026/12/0007', 'sample');
        $this->createInvoiceRecord('INV-PROD-20261202-0009', 'produksi');

        $this->assertSame('INV/SAMPLE/2026/12/0001', $service->generate(InvoiceService::TYPE_SAMPLE, $date));
        $this->assertSame('INV/PROD/2026/12/0001', $service->generate(InvoiceService::TYPE_PROD, $date));

        $this->createInvoiceRecord('INV/PROD/2026/12/0001', 'produksi', 'cancelled');

        $this->assertSame('INV/PROD/2026/12/0002', $service->generate(InvoiceService::TYPE_PROD, $date));
    }

    public function test_it_computes_max_numerically_across_gaps_unordered_ids_and_over_9999(): void
    {
        $service = app(InvoiceService::class);
        $date = CarbonImmutable::create(2026, 12, 2);

        $this->createInvoiceRecord('INV/PROD/2026/12/0010', 'produksi');
        $this->createInvoiceRecord('INV/PROD/2026/12/0003', 'produksi');

        $this->assertSame('INV/PROD/2026/12/0011', $service->generate(InvoiceService::TYPE_PROD, $date));

        $this->createInvoiceRecord('INV/PROD/2026/12/9999', 'produksi');
        $this->assertSame('INV/PROD/2026/12/10000', $service->generate(InvoiceService::TYPE_PROD, $date));

        $this->createInvoiceRecord('INV/PROD/2026/12/10000', 'produksi');
        $this->assertSame('INV/PROD/2026/12/10001', $service->generate(InvoiceService::TYPE_PROD, $date));
    }

    public function test_quotation_approve_creates_sample_and_production_invoices_with_new_format(): void
    {
        $this->actingAs($this->user);

        $pesanan = Pesanan::create([
            'job_ticket_id' => $this->jobTicket->id,
            'produk' => 'Kaos Sample & Mass',
            'requested_product_name' => 'Kaos Sample & Mass',
            'q' => 100,
            'qs' => 2,
            'sample_qty' => 2,
            'harga_sample_per_pcs' => 100000,
            'harga_jual_per_pcs' => 50000,
        ]);

        $pesanan->workflowStatus()->create([
            'design_specs_completed' => true,
            'price_approved' => true,
        ]);

        $quotation = $this->jobTicket->quotations()->create([
            'company_profile_id' => $this->companyProfile->id,
            'customer_id' => $this->customer->id,
            'quotation_number' => 'QUO/2026/12/0001',
            'status' => 'draft',
            'sample_qty' => 2,
            'quantity' => 100,
            'subtotal' => 5000000,
            'tax' => 0,
            'delivery_cost' => 0,
            'grand_total' => 5000000,
            'dp_percentage' => 50,
            'created_by' => $this->user->id,
        ]);

        $this->patch(route('quotations.approve', $quotation->id))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $ym = now()->format('Y/m');
        $sampleInvoice = $this->jobTicket->invoices()->where('kategori_invoice', 'sample')->first();
        $prodInvoice = $this->jobTicket->invoices()->where('kategori_invoice', 'produksi')->first();

        $this->assertNotNull($sampleInvoice);
        $this->assertNotNull($prodInvoice);
        $this->assertSame("INV/SAMPLE/{$ym}/0001", $sampleInvoice->no_invoice);
        $this->assertSame("INV/PROD/{$ym}/0001", $prodInvoice->no_invoice);
    }

    public function test_category_helpers_support_legacy_and_new_invoice_formats(): void
    {
        $profitLossController = app(ProfitLossReportController::class);
        $profitLossMethod = new ReflectionMethod(ProfitLossReportController::class, 'getInvoiceCategory');

        $cases = [
            ['no_invoice' => 'SAMPLE/2026/12/0001', 'kategori_invoice' => null, 'title' => null, 'expected' => 'sample'],
            ['no_invoice' => 'SAMPLE-20261202-0001', 'kategori_invoice' => null, 'title' => null, 'expected' => 'sample'],
            ['no_invoice' => 'INV-SAMPLE-20261202-0001', 'kategori_invoice' => null, 'title' => null, 'expected' => 'sample'],
            ['no_invoice' => 'INV/SAMPLE/2026/12/0001', 'kategori_invoice' => null, 'title' => null, 'expected' => 'sample'],
            ['no_invoice' => 'INV/SAMPLE/2026/12/0002', 'kategori_invoice' => null, 'title' => 'Produk Massal', 'expected' => 'sample'],
            ['no_invoice' => 'INV-PROD-20261202-0001', 'kategori_invoice' => null, 'title' => null, 'expected' => 'production'],
            ['no_invoice' => 'PROD-20261202-0001', 'kategori_invoice' => null, 'title' => 'Produk Sample & Mass', 'expected' => 'production'],
            ['no_invoice' => 'INV-PROD-20261202-0002', 'kategori_invoice' => null, 'title' => 'Produk Sample & Mass', 'expected' => 'production'],
            ['no_invoice' => 'INV/PROD/2026/12/0001', 'kategori_invoice' => null, 'title' => null, 'expected' => 'production'],
            ['no_invoice' => 'INV/PROD/2026/12/0002', 'kategori_invoice' => null, 'title' => 'Produk Sample & Mass', 'expected' => 'production'],
            ['no_invoice' => 'MANUAL-2026-0001', 'kategori_invoice' => null, 'title' => 'Biaya Sample Jaket', 'expected' => 'sample'],
            ['no_invoice' => 'MANUAL-2026-0002', 'kategori_invoice' => null, 'title' => 'Biaya Produksi Jaket', 'expected' => 'production'],
        ];

        foreach ($cases as $case) {
            $invoice = new Invoice([
                'no_invoice' => $case['no_invoice'],
                'kategori_invoice' => $case['kategori_invoice'],
            ]);
            if ($case['title'] !== null) {
                $invoice->title = $case['title'];
            }

            $this->assertSame($case['expected'], $profitLossMethod->invoke($profitLossController, $invoice));
        }

        foreach (['production', 'produksi', 'dp_produksi', ' Produksi ', 'DP_PRODUKSI'] as $prodCategory) {
            $invoice = new Invoice([
                'no_invoice' => 'INV/PROD/2026/12/0001',
                'kategori_invoice' => $prodCategory,
            ]);
            $this->assertSame('production', $profitLossMethod->invoke($profitLossController, $invoice));
        }

        $sampleByCase = new Invoice([
            'no_invoice' => 'INV/SAMPLE/2026/12/0001',
            'kategori_invoice' => ' SAMPLE ',
        ]);
        $this->assertSame('sample', $profitLossMethod->invoke($profitLossController, $sampleByCase));

        $fallbackEmptyCategory = new Invoice([
            'no_invoice' => 'INV/PROD/2026/12/0001',
            'kategori_invoice' => '',
        ]);
        $fallbackEmptyCategory->title = 'Produk Sample & Mass';
        $this->assertSame('production', $profitLossMethod->invoke($profitLossController, $fallbackEmptyCategory));
    }

    public function test_it_ignores_non_numeric_suffixes_handles_lowercase_prefixes_and_uses_current_date_by_default(): void
    {
        $service = app(InvoiceService::class);
        $date = CarbonImmutable::create(2026, 12, 2);

        $this->createInvoiceRecord('INV/PROD/2026/12/0005-REV', 'produksi');
        $this->createInvoiceRecord('INV/PROD/2026/12/ABCD', 'produksi');
        $this->createInvoiceRecord('INV/SAMPLE/2026/12/0050', 'sample');
        $this->createInvoiceRecord('INV/PROD/2025/12/0099', 'produksi');

        $this->assertSame('INV/PROD/2026/12/0001', $service->generate(InvoiceService::TYPE_PROD, $date));

        $this->createInvoiceRecord('inv/sample/2026/12/0051', 'sample');
        $this->assertSame('INV/SAMPLE/2026/12/0052', $service->generate(InvoiceService::TYPE_SAMPLE, $date));

        $this->travelTo(CarbonImmutable::create(2026, 12, 15));
        $this->assertSame('INV/PROD/2026/12/0001', $service->generate(InvoiceService::TYPE_PROD));

        $this->createInvoiceRecord('INV/PROD/2026/12/0001', 'produksi');
        $this->assertSame('INV/PROD/2026/12/0002', $service->generate(InvoiceService::TYPE_PROD));

        $this->travelTo(CarbonImmutable::create(2027, 1, 2));
        $this->assertSame('INV/PROD/2027/01/0001', $service->generate(InvoiceService::TYPE_PROD));
        $this->travelBack();
    }

    public function test_create_production_invoice_increments_sequentially_and_handles_cancelled_recreation(): void
    {
        $this->actingAs($this->user);

        $legacyTicket = $this->createJobTicket('JT-LEGACY-PROD');
        $legacyInvoice = $this->createInvoiceRecordForTicket($legacyTicket, 'INV-PROD-20261202-0009', 'produksi');

        $ticketOne = $this->createJobTicketWithOrderAndQuotation('JT-PROD-SEQ-1', 0, 0, 'QUO/2026/12/1001', 'approved');
        $ticketTwo = $this->createJobTicketWithOrderAndQuotation('JT-PROD-SEQ-2', 0, 0, 'QUO/2026/12/1002', 'approved');

        $service = app(InvoiceService::class);
        $ym = now()->format('Y/m');

        $first = $service->createProductionInvoice($ticketOne);
        $this->assertNotNull($first);
        $this->assertSame("INV/PROD/{$ym}/0001", $first->no_invoice);

        // Cancelled invoice tetap dihitung oleh counter agar tidak bentrok unique constraint
        $first->update(['status_tagihan' => 'cancelled']);
        $service->ensureProductionInvoice($ticketOne->fresh());

        $recreated = $ticketOne->invoices()
            ->where('status_tagihan', '!=', 'cancelled')
            ->latest('id')
            ->first();
        $this->assertNotNull($recreated);
        $this->assertSame("INV/PROD/{$ym}/0002", $recreated->no_invoice);

        $second = $service->createProductionInvoice($ticketTwo);
        $this->assertNotNull($second);
        $this->assertSame("INV/PROD/{$ym}/0003", $second->no_invoice);

        // Invoice lama di database tidak berubah
        $this->assertSame('INV-PROD-20261202-0009', $legacyInvoice->fresh()->no_invoice);
    }

    public function test_quotation_approve_preserves_legacy_invoices_and_increments_independently_across_tickets(): void
    {
        $this->actingAs($this->user);

        $legacyTicket = $this->createJobTicket('JT-LEGACY-QUO');
        $legacySample = $this->createInvoiceRecordForTicket($legacyTicket, 'SAMPLE/2026/12/0008', 'sample');
        $legacyProd = $this->createInvoiceRecordForTicket($legacyTicket, 'INV-PROD-20261202-0008', 'produksi');

        $ticketA = $this->createJobTicketWithOrderAndQuotation('JT-APPR-A', 2, 100000, 'QUO/2026/12/2001', 'draft');
        $ticketB = $this->createJobTicketWithOrderAndQuotation('JT-APPR-B', 0, 0, 'QUO/2026/12/2002', 'draft');
        $ticketC = $this->createJobTicketWithOrderAndQuotation('JT-APPR-C', 3, 75000, 'QUO/2026/12/2003', 'draft');

        $this->patch(route('quotations.approve', $ticketA->quotations()->first()->id))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->patch(route('quotations.approve', $ticketB->quotations()->first()->id))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->patch(route('quotations.approve', $ticketC->quotations()->first()->id))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $ym = now()->format('Y/m');

        $this->assertSame("INV/SAMPLE/{$ym}/0001", $ticketA->invoices()->where('kategori_invoice', 'sample')->value('no_invoice'));
        $this->assertSame("INV/PROD/{$ym}/0001", $ticketA->invoices()->where('kategori_invoice', 'produksi')->value('no_invoice'));

        $this->assertNull($ticketB->invoices()->where('kategori_invoice', 'sample')->first());
        $this->assertSame("INV/PROD/{$ym}/0002", $ticketB->invoices()->where('kategori_invoice', 'produksi')->value('no_invoice'));

        $this->assertSame("INV/SAMPLE/{$ym}/0002", $ticketC->invoices()->where('kategori_invoice', 'sample')->value('no_invoice'));
        $this->assertSame("INV/PROD/{$ym}/0003", $ticketC->invoices()->where('kategori_invoice', 'produksi')->value('no_invoice'));

        $this->assertSame('SAMPLE/2026/12/0008', $legacySample->fresh()->no_invoice);
        $this->assertSame('INV-PROD-20261202-0008', $legacyProd->fresh()->no_invoice);
    }

    public function test_quotation_approve_reuses_existing_unpaid_legacy_sample_invoice_without_renaming_it(): void
    {
        $this->actingAs($this->user);

        $ticket = $this->createJobTicketWithOrderAndQuotation('JT-APPR-LEGACY-SAMPLE', 2, 100000, 'QUO/2026/12/2099', 'draft');
        $existingLegacySample = $this->createInvoiceRecordForTicket($ticket, 'SAMPLE/2026/12/0009', 'sample', 'unpaid');

        $this->patch(route('quotations.approve', $ticket->quotations()->first()->id))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $ym = now()->format('Y/m');

        $this->assertSame(1, $ticket->invoices()->where('kategori_invoice', 'sample')->count());
        $this->assertSame('SAMPLE/2026/12/0009', $existingLegacySample->fresh()->no_invoice);
        $this->assertSame("INV/PROD/{$ym}/0001", $ticket->invoices()->where('kategori_invoice', 'produksi')->value('no_invoice'));
    }

    public function test_invoices_print_pdf_handles_new_invoice_formats_safely(): void
    {
        $this->actingAs($this->user);

        Pesanan::create([
            'job_ticket_id' => $this->jobTicket->id,
            'produk' => 'Kaos Polos',
            'requested_product_name' => 'Kaos Polos',
            'q' => 50,
            'qs' => 2,
            'sample_qty' => 2,
            'harga_sample_per_pcs' => 100000,
            'harga_jual_per_pcs' => 50000,
        ]);

        $prodInvoice = Invoice::create([
            'job_ticket_id' => $this->jobTicket->id,
            'no_invoice' => 'INV/PROD/2026/12/0001',
            'kategori_invoice' => 'produksi',
            'total_tagihan' => 2500000,
            'dp_percentage' => 50,
            'delivery_cost' => 0,
            'status_tagihan' => 'unpaid',
            'tgl_jatuh_tempo' => '2026-12-31',
        ]);

        $sampleInvoice = $this->createInvoiceRecord('INV/SAMPLE/2026/12/0001', 'sample');

        $prodPdfResponse = $this->get(route('invoices.print', $prodInvoice->id));
        $prodPdfResponse->assertOk();
        $this->assertStringContainsString('application/pdf', (string) $prodPdfResponse->headers->get('content-type'));
        $prodDisposition = (string) $prodPdfResponse->headers->get('content-disposition');
        $this->assertStringContainsString('INV-PROD-2026-12-0001 - PT Customer Test - Kaos Polos.pdf', $prodDisposition);
        $this->assertStringNotContainsString('INV/PROD/2026/12/0001', $prodDisposition);

        $dpPdfResponse = $this->get(route('invoices.print', ['invoice' => $prodInvoice->id, 'document' => 'dp']));
        $dpPdfResponse->assertOk();
        $dpDisposition = (string) $dpPdfResponse->headers->get('content-disposition');
        $this->assertStringContainsString('INV-PROD-2026-12-0001 - PT Customer Test - Kaos Polos - DP Produksi.pdf', $dpDisposition);
        $this->assertStringNotContainsString('INV/PROD/2026/12/0001', $dpDisposition);

        $samplePdfResponse = $this->get(route('invoices.print', $sampleInvoice->id));
        $samplePdfResponse->assertOk();
        $sampleDisposition = (string) $samplePdfResponse->headers->get('content-disposition');
        $this->assertStringContainsString('INV-SAMPLE-2026-12-0001 - PT Customer Test - Kaos Polos.pdf', $sampleDisposition);
        $this->assertStringNotContainsString('INV/SAMPLE/2026/12/0001', $sampleDisposition);
    }

    public function test_no_duplicate_invoice_number_generators_remain_in_controllers(): void
    {
        $this->assertFalse(method_exists(ProductionRunController::class, 'generateInvoiceNumber'));
        $this->assertFalse(method_exists(ProductionRunController::class, 'generateProductionInvoiceIfNotExists'));
        $this->assertFalse(method_exists(QuotationController::class, 'generateInvoiceNumber'));
    }

    public function test_document_filename_and_export_word_handle_new_invoice_formats(): void
    {
        $this->actingAs($this->user);

        $this->assertSame(
            'INV-PROD-2026-12-0001 - PT Customer Test - Kaos Polos - DP Produksi.pdf',
            DocumentFilename::make('INV/PROD/2026/12/0001', 'PT Customer Test', ['Kaos Polos'], 'DP Produksi')
        );

        $this->assertSame(
            'INV-SAMPLE-2026-12-0001 - PT Customer Test - Kaos Polos.pdf',
            DocumentFilename::make('INV/SAMPLE/2026/12/0001', 'PT Customer Test', ['Kaos Polos'])
        );

        $prodInvoice = $this->createInvoiceRecord('INV/PROD/2026/12/0001', 'produksi');
        $prodResponse = $this->get(route('invoices.export-word', $prodInvoice->id));
        $prodResponse->assertOk();
        $this->assertStringContainsString(
            'INV-PROD-2026-12-0001.docx',
            (string) $prodResponse->headers->get('content-disposition')
        );

        $sampleInvoice = $this->createInvoiceRecord('INV/SAMPLE/2026/12/0001', 'sample');
        $sampleResponse = $this->get(route('invoices.export-word', $sampleInvoice->id));
        $sampleResponse->assertOk();
        $this->assertStringContainsString(
            'INV-SAMPLE-2026-12-0001.docx',
            (string) $sampleResponse->headers->get('content-disposition')
        );
    }

    public function test_it_resets_sample_counter_monthly_and_counts_cancelled_sample_invoices(): void
    {
        $service = app(InvoiceService::class);

        $this->createInvoiceRecord('INV/SAMPLE/2026/11/0008', 'sample');
        $this->createInvoiceRecord('INV/SAMPLE/2026/12/0001', 'sample', 'cancelled');
        $this->createInvoiceRecord('INV/SAMPLE/2026/12/0002', 'sample', 'Cancelled');

        $this->assertSame('INV/SAMPLE/2026/11/0009', $service->generate(InvoiceService::TYPE_SAMPLE, CarbonImmutable::create(2026, 11, 30)));
        $this->assertSame('INV/SAMPLE/2026/12/0003', $service->generate(InvoiceService::TYPE_SAMPLE, CarbonImmutable::create(2026, 12, 2)));
        $this->assertSame('INV/SAMPLE/2027/01/0001', $service->generate(InvoiceService::TYPE_SAMPLE, CarbonImmutable::create(2027, 1, 1)));
    }

    public function test_it_keeps_numeric_max_when_five_digit_number_precedes_four_digit_number(): void
    {
        $service = app(InvoiceService::class);
        $date = CarbonImmutable::create(2026, 12, 2);

        $this->createInvoiceRecord('INV/PROD/2026/12/10000', 'produksi');
        $this->createInvoiceRecord('INV/PROD/2026/12/9999', 'produksi');

        $this->assertSame('INV/PROD/2026/12/10001', $service->generate(InvoiceService::TYPE_PROD, $date));
    }

    public function test_ensure_production_invoice_is_idempotent_when_active_invoice_exists(): void
    {
        $this->actingAs($this->user);

        $ticket = $this->createJobTicketWithOrderAndQuotation('JT-PROD-IDEMP', 0, 0, 'QUO/2026/12/3001', 'approved');
        $service = app(InvoiceService::class);
        $ym = now()->format('Y/m');

        $service->ensureProductionInvoice($ticket);
        $service->ensureProductionInvoice($ticket->fresh());
        $this->assertNull($service->createProductionInvoice($ticket->fresh()));

        $prodInvoices = $ticket->invoices()->where('kategori_invoice', 'produksi')->pluck('no_invoice')->all();
        $this->assertSame(["INV/PROD/{$ym}/0001"], $prodInvoices);
    }

    public function test_legacy_invoices_remain_exportable_to_pdf_and_word(): void
    {
        $this->actingAs($this->user);

        Pesanan::create([
            'job_ticket_id' => $this->jobTicket->id,
            'produk' => 'Kaos Polos',
            'requested_product_name' => 'Kaos Polos',
            'q' => 100,
            'qs' => 2,
            'harga_jual_per_pcs' => 50000,
        ]);

        $cases = [
            [
                'no_invoice' => 'SAMPLE/2026/12/0001',
                'kategori' => 'sample',
                'query' => [],
                'expectedPdf' => 'SAMPLE-2026-12-0001 - PT Customer Test - Kaos Polos.pdf',
                'expectedDocx' => 'SAMPLE-2026-12-0001.docx',
            ],
            [
                'no_invoice' => 'INV-PROD-20261202-0001',
                'kategori' => 'produksi',
                'query' => ['document' => 'full'],
                'expectedPdf' => 'INV-PROD-20261202-0001 - PT Customer Test - Kaos Polos - Invoice.pdf',
                'expectedDocx' => 'INV-PROD-20261202-0001.docx',
            ],
        ];

        foreach ($cases as $case) {
            $invoice = $this->createInvoiceRecord($case['no_invoice'], $case['kategori']);

            $pdfResponse = $this->get(route('invoices.print', array_merge(['invoice' => $invoice->id], $case['query'])));
            $pdfResponse->assertOk();
            $pdfDisposition = (string) $pdfResponse->headers->get('content-disposition');
            $this->assertStringContainsString($case['expectedPdf'], $pdfDisposition);
            $this->assertStringNotContainsString('/', $pdfDisposition);

            $docxResponse = $this->get(route('invoices.export-word', array_merge(['invoice' => $invoice->id], $case['query'])));
            $docxResponse->assertOk();
            $docxDisposition = (string) $docxResponse->headers->get('content-disposition');
            $this->assertStringContainsString($case['expectedDocx'], $docxDisposition);
            $this->assertStringNotContainsString('/', $docxDisposition);
        }
    }

    public function test_payment_verification_and_profit_loss_report_work_with_legacy_and_new_formats(): void
    {
        $this->actingAs($this->user);

        $pesanan = Pesanan::create([
            'job_ticket_id' => $this->jobTicket->id,
            'produk' => 'Kaos Laba Rugi',
            'requested_product_name' => 'Kaos Laba Rugi',
            'q' => 100,
            'qs' => 2,
            'sample_qty' => 2,
            'harga_sample_per_pcs' => 100000,
            'harga_jual_per_pcs' => 50000,
        ]);

        $pesanan->workflowStatus()->create([
            'quotation_approved' => true,
        ]);

        $legacySample = $this->createInvoiceRecord('SAMPLE/2026/11/0001', 'sample');
        $newSample = $this->createInvoiceRecord('INV/SAMPLE/2026/12/0001', 'sample');
        $legacyProd = $this->createInvoiceRecord('INV-PROD-20261101-0001', 'produksi');
        $newProd = $this->createInvoiceRecord('INV/PROD/2026/12/0001', 'produksi');
        $cancelledProd = $this->createInvoiceRecord('INV/PROD/2026/12/0002', 'produksi', 'cancelled');

        foreach ([$legacySample, $newSample, $legacyProd, $newProd] as $invoice) {
            $payment = Payment::create([
                'invoice_id' => $invoice->id,
                'tgl_bayar' => now()->toDateString(),
                'jumlah_bayar' => $invoice->total_tagihan,
                'metode_pembayaran' => 'transfer',
                'status' => 'pending',
            ]);

            $this->patch(route('payments.verify', $payment->id))->assertRedirect();
            $this->assertSame('paid', $invoice->fresh()->status_tagihan);
        }

        $profitLossController = app(ProfitLossReportController::class);
        $categoryMethod = new ReflectionMethod(ProfitLossReportController::class, 'getInvoiceCategory');
        $mapRowMethod = new ReflectionMethod(ProfitLossReportController::class, 'mapReportRow');

        $prodWithSampleTitle = new Invoice(['no_invoice' => 'INV/PROD/2026/12/0099', 'kategori_invoice' => '  PRODUKSI  ']);
        $prodWithSampleTitle->title = 'Sample Jacket';
        $this->assertSame('production', $categoryMethod->invoke($profitLossController, $prodWithSampleTitle));

        $order = $pesanan->fresh(['jobTicket.customer', 'jobTicket.pesanans', 'jobTicket.invoices.payments', 'materialSpecs.material', 'manufacturingSpecs']);
        $sampleRow = $mapRowMethod->invoke($profitLossController, $order, 'sample');
        $prodRow = $mapRowMethod->invoke($profitLossController, $order, 'production');

        $this->assertEquals(2000000.0, $sampleRow['revenue']);
        $this->assertEquals(2000000.0, $sampleRow['paidRevenue']);
        $this->assertEquals(2000000.0, $prodRow['revenue']);
        $this->assertEquals(2000000.0, $prodRow['paidRevenue']);
        $this->assertSame('cancelled', $cancelledProd->fresh()->status_tagihan);
    }

    public function test_create_with_generated_number_retries_on_unique_collision_outside_and_inside_transaction(): void
    {
        $service = app(InvoiceService::class);
        $december = CarbonImmutable::create(2026, 12, 2);

        $injectedOutside = false;
        $injectedInside = false;
        $injectedExhausted = false;

        DB::listen(function ($query) use (&$injectedOutside, &$injectedInside, &$injectedExhausted): void {
            $sql = strtolower($query->sql);
            $binding = $query->bindings[0] ?? null;

            if (! $injectedOutside && str_contains($sql, 'from "invoices"') && $binding === 'INV/PROD/2026/12/%') {
                $injectedOutside = true;
                $this->createInvoiceRecord('INV/PROD/2026/12/0001', 'produksi');
            }

            if (! $injectedInside && str_contains($sql, 'from "invoices"') && $binding === 'INV/SAMPLE/2026/12/%') {
                $injectedInside = true;
                $this->createInvoiceRecord('INV/SAMPLE/2026/12/0001', 'sample');
            }

            if (! $injectedExhausted && str_contains($sql, 'from "invoices"') && $binding === 'INV/PROD/2026/10/%') {
                $injectedExhausted = true;
                $this->createInvoiceRecord('INV/PROD/2026/10/0001', 'produksi');
            }
        });

        // 1. Dipanggil di luar transaksi luar
        $outsideAttempts = [];
        $createdOutside = $service->createWithGeneratedNumber(
            InvoiceService::TYPE_PROD,
            function (string $noInvoice) use (&$outsideAttempts): Invoice {
                $outsideAttempts[] = $noInvoice;

                return $this->createInvoiceRecord($noInvoice, 'produksi');
            },
            $december
        );

        $this->assertSame(['INV/PROD/2026/12/0001', 'INV/PROD/2026/12/0002'], $outsideAttempts);
        $this->assertSame('INV/PROD/2026/12/0002', $createdOutside->no_invoice);
        $this->assertTrue(Invoice::where('no_invoice', 'INV/PROD/2026/12/0001')->exists());
        $this->assertTrue(Invoice::where('no_invoice', 'INV/PROD/2026/12/0002')->exists());

        // 2. Dipanggil di dalam DB::transaction() luar -> savepoint rollback tanpa merusak state transaksi luar
        $insideAttempts = [];
        [$outerPesanan, $createdInside] = DB::transaction(function () use ($service, $december, &$insideAttempts): array {
            $pesanan = Pesanan::create([
                'job_ticket_id' => $this->jobTicket->id,
                'produk' => 'Outer Transaction Item',
                'requested_product_name' => 'Outer Transaction Item',
                'q' => 10,
                'harga_jual_per_pcs' => 50000,
            ]);

            $invoice = $service->createWithGeneratedNumber(
                InvoiceService::TYPE_SAMPLE,
                function (string $noInvoice) use (&$insideAttempts): Invoice {
                    $insideAttempts[] = $noInvoice;

                    return $this->createInvoiceRecord($noInvoice, 'sample');
                },
                $december
            );

            return [$pesanan, $invoice];
        });

        $this->assertSame(['INV/SAMPLE/2026/12/0001', 'INV/SAMPLE/2026/12/0002'], $insideAttempts);
        $this->assertSame('INV/SAMPLE/2026/12/0002', $createdInside->no_invoice);
        $this->assertTrue(Invoice::where('no_invoice', 'INV/SAMPLE/2026/12/0001')->exists());
        $this->assertTrue(Invoice::where('no_invoice', 'INV/SAMPLE/2026/12/0002')->exists());
        $this->assertNotNull($outerPesanan->fresh());
        $this->assertSame(0, DB::transactionLevel());

        // 3. Validasi maxAttempts < 1 dan rethrow saat batas percobaan habis
        try {
            $service->createWithGeneratedNumber(InvoiceService::TYPE_PROD, static fn () => null, $december, 0);
            $this->fail('Expected InvalidArgumentException when maxAttempts < 1.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $exhaustedAttempts = [];
        try {
            $service->createWithGeneratedNumber(
                InvoiceService::TYPE_PROD,
                function (string $noInvoice) use (&$exhaustedAttempts): Invoice {
                    $exhaustedAttempts[] = $noInvoice;

                    return $this->createInvoiceRecord($noInvoice, 'produksi');
                },
                CarbonImmutable::create(2026, 10, 1),
                1
            );
            $this->fail('Expected QueryException when maxAttempts is exhausted.');
        } catch (QueryException) {
            $this->assertSame(['INV/PROD/2026/10/0001'], $exhaustedAttempts);
        }
    }

    public function test_create_with_generated_number_does_not_swallow_or_retry_non_duplicate_query_exceptions(): void
    {
        $service = app(InvoiceService::class);
        $date = CarbonImmutable::create(2026, 12, 2);

        // 1. NOT NULL violation pada kolom lain (query SQL tetap memuat kolom no_invoice)
        $notNullOtherAttempts = 0;
        try {
            $service->createWithGeneratedNumber(
                InvoiceService::TYPE_PROD,
                function (string $noInvoice) use (&$notNullOtherAttempts): Invoice {
                    $notNullOtherAttempts++;

                    return Invoice::create([
                        'job_ticket_id' => $this->jobTicket->id,
                        'no_invoice' => $noInvoice,
                        'kategori_invoice' => 'produksi',
                        'total_tagihan' => 1000000,
                        'delivery_cost' => 0,
                        'status_tagihan' => 'unpaid',
                        'tgl_jatuh_tempo' => null,
                    ]);
                },
                $date
            );
            $this->fail('Expected QueryException for NOT NULL tgl_jatuh_tempo.');
        } catch (QueryException) {
            $this->assertSame(1, $notNullOtherAttempts);
        }

        // 2. NOT NULL violation pada kolom no_invoice sendiri
        $notNullInvoiceNoAttempts = 0;
        try {
            $service->createWithGeneratedNumber(
                InvoiceService::TYPE_PROD,
                function () use (&$notNullInvoiceNoAttempts): Invoice {
                    $notNullInvoiceNoAttempts++;

                    return Invoice::create([
                        'job_ticket_id' => $this->jobTicket->id,
                        'no_invoice' => null,
                        'kategori_invoice' => 'produksi',
                        'total_tagihan' => 1000000,
                        'delivery_cost' => 0,
                        'status_tagihan' => 'unpaid',
                        'tgl_jatuh_tempo' => '2026-12-31',
                    ]);
                },
                $date
            );
            $this->fail('Expected QueryException for NOT NULL no_invoice.');
        } catch (QueryException) {
            $this->assertSame(1, $notNullInvoiceNoAttempts);
        }

        // 3. FOREIGN KEY violation pada job_ticket_id
        DB::statement('PRAGMA foreign_keys = ON');
        $foreignKeyAttempts = 0;
        try {
            $service->createWithGeneratedNumber(
                InvoiceService::TYPE_PROD,
                function (string $noInvoice) use (&$foreignKeyAttempts): Invoice {
                    $foreignKeyAttempts++;

                    return Invoice::create([
                        'job_ticket_id' => 999999,
                        'no_invoice' => $noInvoice,
                        'kategori_invoice' => 'produksi',
                        'total_tagihan' => 1000000,
                        'delivery_cost' => 0,
                        'status_tagihan' => 'unpaid',
                        'tgl_jatuh_tempo' => '2026-12-31',
                    ]);
                },
                $date
            );
            $this->fail('Expected QueryException for FOREIGN KEY job_ticket_id.');
        } catch (QueryException) {
            $this->assertSame(1, $foreignKeyAttempts);
        }
    }

    public function test_it_normalizes_date_timezone_to_app_timezone_without_mutating_caller_object(): void
    {
        $service = app(InvoiceService::class);
        $originalTimezone = config('app.timezone');

        config(['app.timezone' => 'Asia/Jakarta']);

        try {
            $utcImmutable = new DateTimeImmutable('2026-12-31 20:00:00', new DateTimeZone('UTC'));
            $this->assertSame('INV/PROD/2027/01/0001', $service->generate(InvoiceService::TYPE_PROD, $utcImmutable));
            $this->assertSame('UTC', $utcImmutable->getTimezone()->getName());
            $this->assertSame('2026-12-31 20:00:00', $utcImmutable->format('Y-m-d H:i:s'));

            $utcMutable = new DateTime('2026-12-31 20:00:00', new DateTimeZone('UTC'));
            $this->assertSame('INV/PROD/2027/01/0001', $service->generate(InvoiceService::TYPE_PROD, $utcMutable));
            $this->assertSame('UTC', $utcMutable->getTimezone()->getName());
            $this->assertSame('2026-12-31 20:00:00', $utcMutable->format('Y-m-d H:i:s'));

            $utcCarbon = Carbon::create(2026, 12, 31, 20, 0, 0, 'UTC');
            $this->assertSame('INV/PROD/2027/01/0001', $service->generate(InvoiceService::TYPE_PROD, $utcCarbon));
            $this->assertSame('UTC', $utcCarbon->timezoneName);
            $this->assertSame('2026-12-31 20:00:00', $utcCarbon->format('Y-m-d H:i:s'));
        } finally {
            config(['app.timezone' => $originalTimezone]);
        }
    }

    public function test_create_with_generated_number_handles_mysql_and_pgsql_duplicate_drivers_and_ignores_other_unique_keys(): void
    {
        $service = app(InvoiceService::class);
        $date = CarbonImmutable::create(2026, 12, 2);

        // 1. MySQL SQLSTATE 23000 + driver code 1062 pada invoices_no_invoice_unique -> retry
        $mysqlAttempts = [];
        $mysqlCreated = $service->createWithGeneratedNumber(
            InvoiceService::TYPE_PROD,
            function (string $noInvoice) use (&$mysqlAttempts): Invoice {
                $mysqlAttempts[] = $noInvoice;

                if (count($mysqlAttempts) === 1) {
                    throw $this->makeDriverQueryException(
                        '23000',
                        1062,
                        "Duplicate entry '{$noInvoice}' for key 'invoices.invoices_no_invoice_unique'",
                        'insert into `invoices` (`no_invoice`) values (?)'
                    );
                }

                return $this->createInvoiceRecord($noInvoice, 'produksi');
            },
            $date
        );

        $this->assertSame(['INV/PROD/2026/12/0001', 'INV/PROD/2026/12/0002'], $mysqlAttempts);
        $this->assertSame('INV/PROD/2026/12/0002', $mysqlCreated->no_invoice);

        // 2. PostgreSQL SQLSTATE 23505 pada invoices_no_invoice_unique -> retry
        $pgsqlAttempts = [];
        $pgsqlCreated = $service->createWithGeneratedNumber(
            InvoiceService::TYPE_SAMPLE,
            function (string $noInvoice) use (&$pgsqlAttempts): Invoice {
                $pgsqlAttempts[] = $noInvoice;

                if (count($pgsqlAttempts) === 1) {
                    throw $this->makeDriverQueryException(
                        '23505',
                        7,
                        'ERROR: duplicate key value violates unique constraint "invoices_no_invoice_unique"',
                        'insert into "invoices" ("no_invoice") values (?)'
                    );
                }

                return $this->createInvoiceRecord($noInvoice, 'sample');
            },
            $date
        );

        $this->assertSame(['INV/SAMPLE/2026/12/0001', 'INV/SAMPLE/2026/12/0002'], $pgsqlAttempts);
        $this->assertSame('INV/SAMPLE/2026/12/0002', $pgsqlCreated->no_invoice);

        // 3. MySQL 1062 pada key unik LAIN padahal query SQL memuat kata no_invoice -> tidak retry
        $otherMysqlUniqueAttempts = 0;
        try {
            $service->createWithGeneratedNumber(
                InvoiceService::TYPE_PROD,
                function (string $noInvoice) use (&$otherMysqlUniqueAttempts): Invoice {
                    $otherMysqlUniqueAttempts++;

                    throw $this->makeDriverQueryException(
                        '23000',
                        1062,
                        "Duplicate entry 'EXT-REF-001' for key 'invoices.invoices_external_ref_unique'",
                        "insert into `invoices` (`no_invoice`, `external_ref`) values ('{$noInvoice}', 'EXT-REF-001')"
                    );
                },
                $date
            );
            $this->fail('Expected QueryException for non-no_invoice MySQL unique key violation.');
        } catch (QueryException) {
            $this->assertSame(1, $otherMysqlUniqueAttempts);
        }

        // 4. SQLite real UNIQUE constraint violation pada tabel/kolom lain di dalam callback -> tidak retry
        $otherSqliteUniqueAttempts = 0;
        try {
            $service->createWithGeneratedNumber(
                InvoiceService::TYPE_PROD,
                function (string $noInvoice) use (&$otherSqliteUniqueAttempts): Invoice {
                    $otherSqliteUniqueAttempts++;
                    User::factory()->create(['email' => $this->user->email]);

                    return $this->createInvoiceRecord($noInvoice, 'produksi');
                },
                $date
            );
            $this->fail('Expected QueryException for duplicate users.email.');
        } catch (QueryException) {
            $this->assertSame(1, $otherSqliteUniqueAttempts);
        }
    }

    public function test_create_with_generated_number_rolls_back_partial_writes_in_failed_attempts_across_multi_collision(): void
    {
        $service = app(InvoiceService::class);
        $date = CarbonImmutable::create(2026, 9, 15);
        $injected = false;

        DB::listen(function ($query) use (&$injected): void {
            $sql = strtolower($query->sql);
            $binding = $query->bindings[0] ?? null;

            if (! $injected && str_contains($sql, 'from "invoices"') && $binding === 'INV/PROD/2026/09/%') {
                $injected = true;
                $this->createInvoiceRecord('INV/PROD/2026/09/0001', 'produksi');
                $this->createInvoiceRecord('INV/PROD/2026/09/0002', 'produksi');
            }
        });

        $attempts = [];
        $created = DB::transaction(function () use ($service, $date, &$attempts): Invoice {
            return $service->createWithGeneratedNumber(
                InvoiceService::TYPE_PROD,
                function (string $noInvoice) use (&$attempts): Invoice {
                    $attempts[] = $noInvoice;

                    Pesanan::create([
                        'job_ticket_id' => $this->jobTicket->id,
                        'produk' => "Side Effect {$noInvoice}",
                        'requested_product_name' => "Side Effect {$noInvoice}",
                        'q' => 1,
                        'harga_jual_per_pcs' => 10000,
                    ]);

                    return $this->createInvoiceRecord($noInvoice, 'produksi');
                },
                $date
            );
        });

        $this->assertSame([
            'INV/PROD/2026/09/0001',
            'INV/PROD/2026/09/0002',
            'INV/PROD/2026/09/0003',
        ], $attempts);
        $this->assertSame('INV/PROD/2026/09/0003', $created->no_invoice);
        $this->assertSame(
            ['Side Effect INV/PROD/2026/09/0003'],
            Pesanan::where('job_ticket_id', $this->jobTicket->id)->pluck('produk')->all()
        );
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_quotation_approve_and_production_invoice_retry_on_number_collision(): void
    {
        $this->actingAs($this->user);

        $ticket = $this->createJobTicketWithOrderAndQuotation('JT-RACE-APPROVE', 2, 100000, 'QUO/2026/12/9101', 'draft');
        $otherTicket = $this->createJobTicket('JT-RACE-OTHER');
        $ym = now()->format('Y/m');
        $samplePrefix = "INV/SAMPLE/{$ym}/";
        $prodPrefix = "INV/PROD/{$ym}/";

        $injectedSample = false;
        $injectedProd = false;

        DB::listen(function ($query) use (&$injectedSample, &$injectedProd, $otherTicket, $samplePrefix, $prodPrefix): void {
            $sql = strtolower($query->sql);
            $binding = $query->bindings[0] ?? null;

            if (! $injectedSample && str_contains($sql, 'from "invoices"') && $binding === $samplePrefix.'%') {
                $injectedSample = true;
                $this->createInvoiceRecordForTicket($otherTicket, $samplePrefix.'0001', 'sample');
            }

            if (! $injectedProd && str_contains($sql, 'from "invoices"') && $binding === $prodPrefix.'%') {
                $injectedProd = true;
                $this->createInvoiceRecordForTicket($otherTicket, $prodPrefix.'0001', 'produksi');
            }
        });

        $this->patch(route('quotations.approve', $ticket->quotations()->first()->id))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $sampleInvoice = $ticket->invoices()->where('kategori_invoice', 'sample')->first();
        $prodInvoice = $ticket->invoices()->where('kategori_invoice', 'produksi')->first();

        $this->assertNotNull($sampleInvoice);
        $this->assertNotNull($prodInvoice);
        $this->assertSame($samplePrefix.'0002', $sampleInvoice->no_invoice);
        $this->assertSame($prodPrefix.'0002', $prodInvoice->no_invoice);
        $this->assertSame(1, $sampleInvoice->items()->count());
        $this->assertSame(1, $prodInvoice->items()->count());
        $this->assertSame('approved', $ticket->quotations()->first()->fresh()->status);
        $this->assertSame(0, DB::transactionLevel());
    }

    private function makeDriverQueryException(
        string $sqlState,
        int $driverCode,
        string $driverMessage,
        string $sql
    ): QueryException {
        $pdoException = new PDOException("SQLSTATE[{$sqlState}]: {$driverMessage}", (int) $sqlState);
        $pdoException->errorInfo = [$sqlState, $driverCode, $driverMessage];

        return new QueryException('testing', $sql, [], $pdoException);
    }

    private function createJobTicket(string $ticketNo): JobTicket
    {
        return JobTicket::create([
            'no_job_ticket' => $ticketNo,
            'date' => '2026-12-02',
            'deadline' => '2026-12-20',
            'customer_id' => $this->customer->id,
            'company_profile_id' => $this->companyProfile->id,
            'status' => 'Quotation',
            'created_by' => $this->user->id,
        ]);
    }

    private function createJobTicketWithOrderAndQuotation(
        string $ticketNo,
        int $sampleQty,
        float $samplePrice,
        string $quotationNumber,
        string $quotationStatus
    ): JobTicket {
        $jobTicket = $this->createJobTicket($ticketNo);

        $pesanan = Pesanan::create([
            'job_ticket_id' => $jobTicket->id,
            'produk' => 'Kaos Test',
            'requested_product_name' => 'Kaos Test',
            'q' => 100,
            'qs' => $sampleQty,
            'sample_qty' => $sampleQty,
            'harga_sample_per_pcs' => $samplePrice,
            'harga_jual_per_pcs' => 50000,
        ]);

        $pesanan->workflowStatus()->create([
            'design_specs_completed' => true,
            'price_approved' => true,
        ]);

        $jobTicket->quotations()->create([
            'company_profile_id' => $this->companyProfile->id,
            'customer_id' => $this->customer->id,
            'quotation_number' => $quotationNumber,
            'status' => $quotationStatus,
            'sample_qty' => $sampleQty,
            'quantity' => 100,
            'subtotal' => 5000000,
            'tax' => 0,
            'delivery_cost' => 0,
            'grand_total' => 5000000,
            'dp_percentage' => 50,
            'created_by' => $this->user->id,
        ]);

        return $jobTicket->load('pesanans.workflowStatus', 'quotations');
    }

    private function createInvoiceRecord(string $noInvoice, string $kategori, string $status = 'unpaid'): Invoice
    {
        return $this->createInvoiceRecordForTicket($this->jobTicket, $noInvoice, $kategori, $status);
    }

    private function createInvoiceRecordForTicket(JobTicket $jobTicket, string $noInvoice, string $kategori, string $status = 'unpaid'): Invoice
    {
        return Invoice::create([
            'job_ticket_id' => $jobTicket->id,
            'no_invoice' => $noInvoice,
            'kategori_invoice' => $kategori,
            'total_tagihan' => 1000000,
            'delivery_cost' => 0,
            'status_tagihan' => $status,
            'tgl_jatuh_tempo' => '2026-12-31',
        ]);
    }
}
