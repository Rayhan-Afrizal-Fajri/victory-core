<?php

namespace Tests\Feature;

use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\JobTicket;
use App\Models\Payment;
use App\Models\Pesanan;
use App\Models\ProductionRun;
use App\Models\Quotation;
use App\Models\User;
use App\Services\InvoiceService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class JobTicketInvoicePoPayloadTest extends TestCase
{
    private User $user;

    private CompanyProfile $companyProfile;

    private Customer $customer;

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

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['quotation.generate', 'quotation.approve', 'invoices.pay'] as $permission) {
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
    }

    public function test_show_invoices_payload_exposes_po_number_with_job_ticket_fallback(): void
    {
        $this->actingAs($this->user);

        $jobTicket = JobTicket::create([
            'no_job_ticket' => 'JT-PO-001',
            'date' => now()->toDateString(),
            'deadline' => now()->addDays(14)->toDateString(),
            'customer_id' => $this->customer->id,
            'company_profile_id' => $this->companyProfile->id,
            'status' => 'Quotation',
            'created_by' => $this->user->id,
            'customer_po_number' => 'PO-JT-777',
        ]);

        $own = $jobTicket->invoices()->create([
            'no_invoice' => 'INV/PO/0001',
            'kategori_invoice' => 'keseluruhan',
            'total_tagihan' => 1000,
            'tgl_jatuh_tempo' => now()->addDays(7)->toDateString(),
            'customer_po_number' => 'PO-INV-111',
            'notes' => 'catatan invoice',
        ]);
        $fallback = $jobTicket->invoices()->create([
            'no_invoice' => 'INV/PO/0002',
            'kategori_invoice' => 'keseluruhan',
            'total_tagihan' => 2000,
            'tgl_jatuh_tempo' => now()->addDays(7)->toDateString(),
        ]);

        $response = $this->get(route('purchase-orders.show', $jobTicket->id));
        $response->assertOk();

        $invoices = collect($response->viewData('page')['props']['jobTicket']['invoices'] ?? [])->keyBy('id');

        $this->assertSame('PO-INV-111', $invoices[$own->id]['customer_po_number']);
        $this->assertSame('catatan invoice', $invoices[$own->id]['notes']);
        $this->assertSame('PO-JT-777', $invoices[$fallback->id]['customer_po_number']);
        $this->assertNull($invoices[$fallback->id]['notes']);
    }
}
