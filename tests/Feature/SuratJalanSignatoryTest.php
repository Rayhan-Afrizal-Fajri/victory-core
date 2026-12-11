<?php

namespace Tests\Feature;

use App\Models\CompanyDocumentSetting;
use App\Models\CompanyProfile;
use App\Models\Customer;
use App\Models\JobTicket;
use App\Models\SuratJalan;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

class SuratJalanSignatoryTest extends TestCase
{
    private User $user;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::dropAllTables();

        $mysqlOnly = [
            '2026_09_26_075216_modify_quotations_table.php',
            '2026_10_03_000002_backfill_existing_quotation_snapshots.php',
            '2026_10_12_000001_update_job_ticket_id_cascade_on_quotations_table.php',
        ];
        $files = glob(database_path('migrations/*.php')) ?: [];
        sort($files);
        foreach ($files as $file) {
            $basename = basename($file);
            if (in_array($basename, $mysqlOnly, true)) {
                if ($basename === '2026_09_26_075216_modify_quotations_table.php' && Schema::hasTable('quotations')) {
                    Schema::table('quotations', function (Blueprint $table) {
                        $table->unsignedBigInteger('job_ticket_id')->nullable()->change();
                    });
                }

                continue;
            }
            Artisan::call('migrate', ['--path' => 'database/migrations/'.$basename]);
        }

        Storage::fake('public');
        $this->user = User::factory()->create(['is_active' => true]);
        $this->customer = Customer::create(['nama' => 'Budi', 'nama_perusahaan' => 'CV X', 'kontak' => '08', 'alamat_detail' => 'Jl']);
        $this->actingAs($this->user);
    }

    private function profile(string $name): CompanyProfile
    {
        return CompanyProfile::create([
            'company_name' => $name, 'company_type' => 'pkp', 'bank_type' => 'BCA', 'tax_percentage' => 11,
            'account_number' => '1', 'account_name' => $name, 'address' => 'Alamat', 'swift_code' => 'X',
        ]);
    }

    private function suratJalan(?CompanyProfile $own, CompanyProfile $ticketProfile, string $no): SuratJalan
    {
        $ticket = JobTicket::create([
            'no_job_ticket' => 'JT-'.$no, 'date' => now()->toDateString(), 'deadline' => now()->addDays(3)->toDateString(),
            'customer_id' => $this->customer->id, 'company_profile_id' => $ticketProfile->id,
            'customer_nama_snapshot' => 'Budi', 'customer_perusahaan_snapshot' => 'CV X',
            'status' => 'Invoice', 'created_by' => $this->user->id,
        ]);

        return SuratJalan::create([
            'job_ticket_id' => $ticket->id, 'company_profile_id' => $own?->id, 'customer_id' => $this->customer->id,
            'surat_jalan_number' => 'SJ/2026/12/'.$no, 'delivery_date' => now()->toDateString(),
            'customer_name_snapshot' => 'Budi', 'created_by' => $this->user->id,
        ]);
    }

    private function captureViewData(): \ArrayObject
    {
        $captured = new \ArrayObject;
        View::composer('pdf.surat-jalan.show', function ($view) use ($captured) {
            $captured['data'] = $view->getData();
        });

        return $captured;
    }

    public function test_pdf_uses_signatory_of_the_document_company_and_hide_stamp_is_per_company(): void
    {
        Storage::disk('public')->put('document-settings/stamps/g.png', 'g');
        Storage::disk('public')->put('document-settings/stamps/a.png', 'a');
        Storage::disk('public')->put('document-settings/signatures/g.png', 's');
        CompanyDocumentSetting::create(['signer_name' => 'Global', 'signer_title' => 'Dir', 'signature_path' => 'document-settings/signatures/g.png', 'stamp_path' => 'document-settings/stamps/g.png']);

        $a = $this->profile('A');
        $b = $this->profile('B');
        $c = $this->profile('C');
        CompanyDocumentSetting::create(['company_profile_id' => $a->id, 'signer_name' => 'Nama A', 'stamp_path' => 'document-settings/stamps/a.png']);
        CompanyDocumentSetting::create(['company_profile_id' => $b->id, 'hide_stamp' => true]);

        $sjA = $this->suratJalan($a, $a, '0001');
        $sjB = $this->suratJalan($b, $b, '0002');
        $sjC = $this->suratJalan($c, $c, '0003');
        // company_profile_id kosong di SJ -> jatuh ke profil job ticket (A)
        $sjFallback = $this->suratJalan(null, $a, '0004');

        $captured = $this->captureViewData();

        $disk = Storage::disk('public');
        $expect = [
            [$sjA, 'Nama A', $disk->path('document-settings/stamps/a.png'), $a->id],
            [$sjB, 'Global', null, $b->id],
            [$sjC, 'Global', $disk->path('document-settings/stamps/g.png'), $c->id],
            [$sjFallback, 'Nama A', $disk->path('document-settings/stamps/a.png'), $a->id],
        ];

        foreach ($expect as [$sj, $name, $stamp, $profileId]) {
            $response = $this->get(route('surat-jalan.print', $sj->id));
            $response->assertOk();
            $this->assertStringContainsString('application/pdf', $response->headers->get('content-type'));
            $data = $captured['data'];
            $this->assertSame($name, $data['signatory']['signer_name'], $sj->surat_jalan_number);
            $this->assertSame($stamp, $data['signatory']['stamp_abs_path'], $sj->surat_jalan_number);
            $this->assertSame($disk->path('document-settings/signatures/g.png'), $data['signatory']['signature_abs_path']);
            $this->assertSame($profileId, $data['companyProfile']?->id, $sj->surat_jalan_number);
        }
    }

    public function test_pdf_without_any_settings_renders_without_signature_or_stamp(): void
    {
        $p = $this->profile('P');
        $sj = $this->suratJalan($p, $p, '0009');
        $captured = $this->captureViewData();

        $this->get(route('surat-jalan.download', $sj->id))->assertOk();

        $this->assertNull($captured['data']['signatory']['signature_abs_path']);
        $this->assertNull($captured['data']['signatory']['stamp_abs_path']);
    }

    public function test_pdf_view_shows_signer_name_and_title_with_victorylabs_fallback(): void
    {
        $p = $this->profile('P');
        $sj = $this->suratJalan($p, $p, '0010');
        $sj->load(['items', 'companyProfile', 'customer', 'jobTicket']);

        $render = fn (array $signatory) => view('pdf.surat-jalan.show', [
            'suratJalan' => $sj, 'companyProfile' => $p, 'signatory' => $signatory,
        ])->render();
        $base = ['signature_abs_path' => null, 'stamp_abs_path' => null];

        $html = $render($base + ['signer_name' => 'Nama Uji', 'signer_title' => 'Jabatan Uji']);
        $this->assertStringContainsString('Nama Uji', $html);
        $this->assertStringContainsString('Jabatan Uji', $html);
        $this->assertStringNotContainsString('VictoryLabs', $html);

        $html = $render($base + ['signer_name' => null, 'signer_title' => null]);
        $this->assertStringContainsString('VictoryLabs', $html);
    }
}
