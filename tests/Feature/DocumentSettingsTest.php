<?php

namespace Tests\Feature;

use App\Models\CompanyDocumentSetting;
use App\Models\CompanyProfile;
use App\Models\User;
use App\Services\Documents\DocumentSignatory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DocumentSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->migrateForSqlite();

        Storage::fake('public');
        $this->actingAs($this->userWithPermissions(['companies.view', 'companies.edit']));
    }

    private function userWithPermissions(array $permissions): User
    {
        $user = User::factory()->create();

        foreach ($permissions as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $user->givePermissionTo($permissions);

        return $user;
    }

    /**
     * RefreshDatabase tidak bisa dipakai di sqlite karena ada migration khusus MySQL;
     * ikuti pola DocumentDocxServiceTest (lewati migration MySQL-only).
     */
    private function migrateForSqlite(): void
    {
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
    }

    private function makeProfile(string $name = 'PT Contoh'): CompanyProfile
    {
        return CompanyProfile::create([
            'company_name' => $name,
            'company_type' => 'pkp',
            'bank_type' => 'BCA',
            'tax_percentage' => 11,
            'account_number' => '123',
            'account_name' => $name,
            'address' => 'Bandung',
        ]);
    }

    private function putGlobal(array $data)
    {
        return $this->put(route('document-settings.global.update'), $data);
    }

    private function putProfile(CompanyProfile $profile, array $data)
    {
        return $this->put(route('document-settings.update', $profile), $data);
    }

    public function test_index_returns_global_and_profiles_with_only_override_values(): void
    {
        $profile = $this->makeProfile();
        CompanyDocumentSetting::create(['signer_name' => 'Global', 'signer_title' => 'Direktur']);
        CompanyDocumentSetting::create(['company_profile_id' => $profile->id, 'signer_title' => 'Presiden Direktur']);

        $this->withoutVite();

        $this->get(route('document-settings.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('admin/master/document-settings/Index')
                ->where('global.signer_name', 'Global')
                ->where('profiles.0.id', $profile->id)
                ->where('profiles.0.setting.signer_name', null)
                ->where('profiles.0.setting.signer_title', 'Presiden Direktur')
                ->has('profiles.0.setting.signature_url')
                ->has('profiles.0.setting.stamp_url'));
    }

    public function test_global_update_stores_files_and_text(): void
    {
        $this->putGlobal([
            'signer_name' => 'Victor Harlim, SE. MBA',
            'signer_title' => 'Direktur',
            'signature' => UploadedFile::fake()->image('ttd.png'),
            'stamp' => UploadedFile::fake()->image('cap.png'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $setting = CompanyDocumentSetting::global();
        $this->assertNotNull($setting);
        $this->assertNull($setting->company_profile_id);
        $this->assertSame('Victor Harlim, SE. MBA', $setting->signer_name);
        $this->assertStringStartsWith('document-settings/signatures/', $setting->signature_path);
        $this->assertStringStartsWith('document-settings/stamps/', $setting->stamp_path);
        Storage::disk('public')->assertExists([$setting->signature_path, $setting->stamp_path]);

        // Update kedua kalinya tidak membuat baris global baru.
        $this->putGlobal(['signer_name' => 'Nama Baru'])->assertSessionHasNoErrors();
        $this->assertSame(1, CompanyDocumentSetting::whereNull('company_profile_id')->count());
    }

    public function test_save_without_files_keeps_existing_files(): void
    {
        $profile = $this->makeProfile();
        $this->putProfile($profile, [
            'signature' => UploadedFile::fake()->image('ttd.png'),
            'stamp' => UploadedFile::fake()->image('cap.png'),
        ])->assertSessionHasNoErrors();

        $setting = $profile->fresh()->documentSetting;
        [$sig, $stamp] = [$setting->signature_path, $setting->stamp_path];

        // Form mengirim signature/stamp null tanpa flag remove.
        $this->putProfile($profile, [
            'signer_name' => 'Ubah Nama',
            'signature' => null,
            'stamp' => null,
            'remove_signature' => false,
            'remove_stamp' => false,
        ])->assertSessionHasNoErrors();

        $setting->refresh();
        $this->assertSame('Ubah Nama', $setting->signer_name);
        $this->assertSame($sig, $setting->signature_path);
        $this->assertSame($stamp, $setting->stamp_path);
        Storage::disk('public')->assertExists([$sig, $stamp]);
    }

    public function test_remove_flags_null_the_columns_and_delete_files(): void
    {
        $this->putGlobal([
            'signature' => UploadedFile::fake()->image('ttd.png'),
            'stamp' => UploadedFile::fake()->image('cap.png'),
        ]);
        $setting = CompanyDocumentSetting::global();
        [$sig, $stamp] = [$setting->signature_path, $setting->stamp_path];

        $this->putGlobal(['remove_stamp' => '1'])->assertSessionHasNoErrors();
        $setting->refresh();
        $this->assertNull($setting->stamp_path);
        $this->assertSame($sig, $setting->signature_path);
        Storage::disk('public')->assertMissing($stamp);
        Storage::disk('public')->assertExists($sig);

        $this->putGlobal(['remove_signature' => true])->assertSessionHasNoErrors();
        $setting->refresh();
        $this->assertNull($setting->signature_path);
        Storage::disk('public')->assertMissing($sig);
    }

    public function test_replacing_a_file_deletes_the_old_one_unless_still_referenced(): void
    {
        $this->putGlobal(['signature' => UploadedFile::fake()->image('a.png')]);
        $old = CompanyDocumentSetting::global()->signature_path;

        $this->putGlobal(['signature' => UploadedFile::fake()->image('b.png')]);
        $new = CompanyDocumentSetting::global()->signature_path;
        $this->assertNotSame($old, $new);
        Storage::disk('public')->assertMissing($old);

        // File yang masih dipakai users.signature tidak boleh terhapus.
        User::factory()->create(['signature' => $new]);
        $this->putGlobal(['remove_signature' => true]);
        Storage::disk('public')->assertExists($new);
    }

    public function test_validation_rejects_non_images_and_wrong_mimes(): void
    {
        $profile = $this->makeProfile();

        $this->putProfile($profile, ['signature' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('signature');
        $this->putProfile($profile, ['stamp' => UploadedFile::fake()->create('x.txt', 10, 'text/plain')])
            ->assertSessionHasErrors('stamp');
        $this->putProfile($profile, ['stamp' => UploadedFile::fake()->image('cap.jpg')])
            ->assertSessionHasErrors('stamp');
        $this->putGlobal(['signature' => UploadedFile::fake()->image('big.png')->size(3000)])
            ->assertSessionHasErrors('signature');

        $this->assertNull($profile->fresh()->documentSetting);
        $this->assertNull(CompanyDocumentSetting::global());
    }

    public function test_company_inherits_global_and_overrides_per_field(): void
    {
        $a = $this->makeProfile('A');
        $b = $this->makeProfile('B');

        $this->putGlobal([
            'signer_name' => 'Global Name',
            'signer_title' => 'Direktur',
            'signature' => UploadedFile::fake()->image('ttd.png'),
            'stamp' => UploadedFile::fake()->image('cap.png'),
        ]);
        $global = CompanyDocumentSetting::global();

        // Tanpa baris sendiri: semua dari global.
        $result = DocumentSignatory::forCompany($a);
        $this->assertSame('Global Name', $result['signer_name']);
        $this->assertSame('Direktur', $result['signer_title']);
        $this->assertSame(Storage::disk('public')->path($global->signature_path), $result['signature_abs_path']);
        $this->assertSame(Storage::disk('public')->path($global->stamp_path), $result['stamp_abs_path']);

        // B menimpa nama dan cap saja.
        $this->putProfile($b, [
            'signer_name' => 'Nama B',
            'signer_title' => '',
            'stamp' => UploadedFile::fake()->image('capb.png'),
        ])->assertSessionHasNoErrors();
        $bSetting = $b->fresh()->documentSetting;
        $this->assertNull($bSetting->signer_title);

        $result = DocumentSignatory::forCompany($b);
        $this->assertSame('Nama B', $result['signer_name']);
        $this->assertSame('Direktur', $result['signer_title']);
        $this->assertSame(Storage::disk('public')->path($global->signature_path), $result['signature_abs_path']);
        $this->assertSame(Storage::disk('public')->path($bSetting->stamp_path), $result['stamp_abs_path']);
        $this->assertNotSame($result['stamp_abs_path'], DocumentSignatory::forCompany($a)['stamp_abs_path']);

        // A tidak terpengaruh override B.
        $this->assertSame('Global Name', DocumentSignatory::forCompany($a)['signer_name']);
    }

    public function test_removing_company_override_falls_back_to_global(): void
    {
        $profile = $this->makeProfile();
        $this->putGlobal(['stamp' => UploadedFile::fake()->image('cap.png')]);
        $global = CompanyDocumentSetting::global();

        $this->putProfile($profile, ['stamp' => UploadedFile::fake()->image('own.png')]);
        $own = $profile->fresh()->documentSetting->stamp_path;
        $this->assertSame(Storage::disk('public')->path($own), DocumentSignatory::forCompany($profile)['stamp_abs_path']);

        $this->putProfile($profile, ['remove_stamp' => '1'])->assertSessionHasNoErrors();

        $this->assertNull($profile->fresh()->documentSetting->stamp_path);
        Storage::disk('public')->assertMissing($own);
        Storage::disk('public')->assertExists($global->stamp_path);
        $this->assertSame(
            Storage::disk('public')->path($global->stamp_path),
            DocumentSignatory::forCompany($profile)['stamp_abs_path']
        );
    }

    public function test_global_removal_leaves_documents_empty(): void
    {
        $profile = $this->makeProfile();
        $this->putGlobal([
            'signer_name' => 'X',
            'signature' => UploadedFile::fake()->image('ttd.png'),
        ]);
        $this->putGlobal(['remove_signature' => 1]);

        $result = DocumentSignatory::forCompany($profile);
        $this->assertNull($result['signature_abs_path']);
        $this->assertSame('X', $result['signer_name']);
    }

    public function test_signatory_never_falls_back_to_random_files_or_users(): void
    {
        // File "nyasar" di folder lama yang dulu dipilih lewat glob()[0].
        Storage::disk('public')->put('signatures/stray.png', 'x');
        Storage::disk('public')->put('stamps/stray.png', 'x');
        $owner = User::factory()->create(['signature' => 'signatures/owner.png', 'name' => 'Owner Lama']);
        Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']);
        $owner->assignRole('Owner');
        $profile = $this->makeProfile();

        foreach ([null, $profile] as $subject) {
            $result = DocumentSignatory::forCompany($subject);
            $this->assertNull($result['signature_abs_path']);
            $this->assertNull($result['stamp_abs_path']);
            $this->assertNull($result['signer_name']);
            $this->assertNull($result['signer_title']);
        }
    }

    public function test_signatory_ignores_paths_whose_file_is_missing(): void
    {
        CompanyDocumentSetting::create(['signature_path' => 'document-settings/signatures/gone.png']);

        $this->assertNull(DocumentSignatory::forCompany(null)['signature_abs_path']);
    }

    private function runBackfill(): object
    {
        $migration = require database_path('migrations/2026_12_11_000002_backfill_company_document_settings.php');
        $migration->up();
        $migration->up(); // idempotent

        return $migration;
    }

    private function makeOwnerWithSignature(string $path = 'signatures/owner.png'): User
    {
        Storage::disk('public')->put($path, 'owner-signature');
        $owner = User::factory()->create(['signature' => $path]);
        $owner->assignRole(Role::firstOrCreate(['name' => 'Owner', 'guard_name' => 'web']));

        return $owner;
    }

    public function test_backfill_copies_owner_signature_and_shared_stamp_into_global(): void
    {
        $this->makeOwnerWithSignature();
        User::factory()->create(['signature' => 'signatures/other.png']); // bukan Owner

        Storage::disk('public')->put('stamps/a.png', 'stamp-a');
        $first = $this->makeProfile('First');
        $same = $this->makeProfile('Same');
        $none = $this->makeProfile('None');
        DB::table('company_profiles')->where('id', $first->id)->update(['stamp' => 'stamps/a.png']);
        DB::table('company_profiles')->where('id', $same->id)->update(['stamp' => 'stamps/a.png']);

        CompanyDocumentSetting::query()->delete();

        $migration = $this->runBackfill();

        $this->assertSame(1, CompanyDocumentSetting::count());
        $global = CompanyDocumentSetting::global();
        $this->assertSame('Victor Harlim, SE. MBA', $global->signer_name);
        $this->assertSame('Direktur', $global->signer_title);
        $this->assertFalse($global->hide_stamp);

        // File disalin, bukan dipakai bersama.
        $this->assertStringStartsWith('document-settings/signatures/', $global->signature_path);
        $this->assertStringStartsWith('document-settings/stamps/', $global->stamp_path);
        $this->assertNotSame('signatures/owner.png', $global->signature_path);
        $this->assertNotSame('stamps/a.png', $global->stamp_path);
        $this->assertSame('owner-signature', Storage::disk('public')->get($global->signature_path));
        $this->assertSame('stamp-a', Storage::disk('public')->get($global->stamp_path));
        Storage::disk('public')->assertExists(['signatures/owner.png', 'stamps/a.png']);
        $this->assertFalse(CompanyDocumentSetting::where('company_profile_id', $none->id)->exists());

        // Menghapus file setting tidak menyentuh file sumber.
        CompanyDocumentSetting::deleteFileIfUnreferenced($global->signature_path);
        $global->update(['signature_path' => null]);
        CompanyDocumentSetting::deleteFileIfUnreferenced(
            DB::table('company_document_settings')->value('stamp_path')
        );
        Storage::disk('public')->assertExists(['signatures/owner.png', 'stamps/a.png']);

        // Kolom lama tetap ada (aman untuk rollback); down() no-op tidak menghapus pengaturan admin.
        $this->assertSame('stamps/a.png', DB::table('company_profiles')->where('id', $first->id)->value('stamp'));
        $migration->down();
        $this->assertSame(1, CompanyDocumentSetting::count());
    }

    public function test_backfill_with_different_company_stamps_leaves_global_stamp_empty_and_overrides_each(): void
    {
        $this->makeOwnerWithSignature();
        Storage::disk('public')->put('stamps/a.png', 'stamp-a');
        Storage::disk('public')->put('stamps/b.png', 'stamp-b');

        $a = $this->makeProfile('A');
        $b = $this->makeProfile('B');
        $c = $this->makeProfile('C');
        $none = $this->makeProfile('None');
        DB::table('company_profiles')->where('id', $a->id)->update(['stamp' => 'stamps/a.png']);
        DB::table('company_profiles')->where('id', $b->id)->update(['stamp' => 'stamps/b.png']);
        DB::table('company_profiles')->where('id', $c->id)->update(['stamp' => 'stamps/a.png']);

        CompanyDocumentSetting::query()->delete();

        $this->runBackfill();

        $global = CompanyDocumentSetting::global();
        $this->assertNull($global->stamp_path);
        $this->assertNotNull($global->signature_path);
        $this->assertSame(4, CompanyDocumentSetting::count()); // global + A + B + C

        $expected = ['a' => [$a, 'stamp-a'], 'b' => [$b, 'stamp-b'], 'c' => [$c, 'stamp-a']];
        $paths = [];
        foreach ($expected as [$profile, $content]) {
            $row = CompanyDocumentSetting::where('company_profile_id', $profile->id)->first();
            $this->assertNotNull($row);
            $this->assertStringStartsWith('document-settings/stamps/', $row->stamp_path);
            $this->assertSame($content, Storage::disk('public')->get($row->stamp_path));
            $this->assertNull($row->signer_name);
            $this->assertNull($row->signature_path);
            $this->assertFalse($row->hide_stamp);
            $paths[] = $row->stamp_path;
        }
        $this->assertCount(3, array_unique($paths)); // tiap profil punya salinan sendiri
        $this->assertFalse(CompanyDocumentSetting::where('company_profile_id', $none->id)->exists());
        Storage::disk('public')->assertExists(['stamps/a.png', 'stamps/b.png']);

        // Profil tanpa cap mewarisi global (kosong).
        $this->assertNull(DocumentSignatory::forCompany($none)['stamp_abs_path']);
        $this->assertNotNull(DocumentSignatory::forCompany($b)['stamp_abs_path']);
    }

    public function test_backfill_with_missing_source_files_leaves_paths_null(): void
    {
        $this->makeOwnerWithSignature('signatures/gone.png');
        Storage::disk('public')->delete('signatures/gone.png');
        $profile = $this->makeProfile();
        DB::table('company_profiles')->where('id', $profile->id)->update(['stamp' => 'stamps/gone.png']);
        CompanyDocumentSetting::query()->delete();

        $this->runBackfill();

        $global = CompanyDocumentSetting::global();
        $this->assertNull($global->signature_path);
        $this->assertNull($global->stamp_path);
        $this->assertSame(1, CompanyDocumentSetting::count());
    }

    public function test_hide_stamp_hides_global_stamp_for_that_company_only(): void
    {
        $a = $this->makeProfile('A');
        $b = $this->makeProfile('B');
        $this->putGlobal(['stamp' => UploadedFile::fake()->image('cap.png')])->assertSessionHasNoErrors();
        $globalStamp = Storage::disk('public')->path(CompanyDocumentSetting::global()->stamp_path);

        $this->putProfile($a, ['hide_stamp' => '1'])->assertSessionHasNoErrors();

        $this->assertTrue($a->fresh()->documentSetting->hide_stamp);
        $this->assertNull(DocumentSignatory::forCompany($a)['stamp_abs_path']);
        $this->assertSame($globalStamp, DocumentSignatory::forCompany($b)['stamp_abs_path']);
        $this->assertSame($globalStamp, DocumentSignatory::forCompany(null)['stamp_abs_path']);

        // Tidak dikirim / kosong: tidak mengubah.
        $this->putProfile($a, ['signer_name' => 'Nama'])->assertSessionHasNoErrors();
        $this->assertTrue($a->fresh()->documentSetting->hide_stamp);
        $this->post(route('document-settings.update', $a), ['_method' => 'put', 'hide_stamp' => ''])->assertSessionHasNoErrors();
        $this->assertTrue($a->fresh()->documentSetting->hide_stamp);

        // Index menampilkan flag.
        $this->withoutVite();
        $this->get(route('document-settings.index'))->assertInertia(fn ($page) => $page
            ->where('profiles.0.setting.hide_stamp', true));

        // FormData "0" mematikan kembali.
        $this->post(route('document-settings.update', $a), ['_method' => 'put', 'hide_stamp' => '0'])->assertSessionHasNoErrors();
        $this->assertFalse($a->fresh()->documentSetting->hide_stamp);
        $this->assertSame($globalStamp, DocumentSignatory::forCompany($a)['stamp_abs_path']);
    }

    public function test_hide_stamp_wins_over_own_stamp_and_global_endpoint_ignores_it(): void
    {
        $profile = $this->makeProfile();
        $this->putProfile($profile, ['stamp' => UploadedFile::fake()->image('own.png'), 'hide_stamp' => '1']);
        $this->assertNull(DocumentSignatory::forCompany($profile)['stamp_abs_path']);

        $this->putGlobal(['stamp' => UploadedFile::fake()->image('cap.png'), 'hide_stamp' => '1'])->assertSessionHasNoErrors();
        $this->assertFalse(CompanyDocumentSetting::global()->hide_stamp);
        $this->assertNotNull(DocumentSignatory::forCompany(null)['stamp_abs_path']);

        $this->putProfile($profile, ['hide_stamp' => 'bukan-boolean'])->assertSessionHasErrors('hide_stamp');
    }

    public function test_remove_stamp_per_company_returns_to_global_even_with_hide_stamp_off(): void
    {
        $profile = $this->makeProfile();
        $this->putGlobal(['stamp' => UploadedFile::fake()->image('cap.png')]);
        $this->putProfile($profile, ['stamp' => UploadedFile::fake()->image('own.png'), 'hide_stamp' => '0']);

        $this->putProfile($profile, ['remove_stamp' => '1']);

        $this->assertSame(
            Storage::disk('public')->path(CompanyDocumentSetting::global()->stamp_path),
            DocumentSignatory::forCompany($profile)['stamp_abs_path']
        );
    }

    public function test_users_without_permission_get_403_and_nothing_changes(): void
    {
        $profile = $this->makeProfile();
        $this->putGlobal(['signer_name' => 'Awal']);

        foreach ([[], ['companies.view']] as $permissions) {
            $this->actingAs($this->userWithPermissions($permissions));

            $this->putGlobal(['signer_name' => 'Diretas'])->assertForbidden();
            $this->putProfile($profile, ['signer_name' => 'Diretas'])->assertForbidden();
        }

        $this->actingAs($this->userWithPermissions([]));
        $this->get(route('document-settings.index'))->assertForbidden();

        $this->actingAs($this->userWithPermissions(['companies.edit']));
        $this->get(route('document-settings.index'))->assertForbidden();

        $this->assertSame('Awal', CompanyDocumentSetting::global()->signer_name);
        $this->assertNull($profile->fresh()->documentSetting);
    }

    public function test_view_permission_can_open_index_but_not_edit(): void
    {
        $this->actingAs($this->userWithPermissions(['companies.view']));
        $this->withoutVite();

        $this->get(route('document-settings.index'))->assertOk();
        $this->putGlobal(['signer_name' => 'X'])->assertForbidden();
    }

    public function test_company_profile_update_no_longer_touches_stamp(): void
    {
        $profile = $this->makeProfile();
        DB::table('company_profiles')->where('id', $profile->id)->update(['stamp' => 'stamps/legacy.png']);

        $this->patch(route('company-profiles.update', $profile), [
            'company_name' => 'Baru',
            'company_type' => 'pkp',
            'bank_type' => 'BCA',
            'tax_percentage' => 11,
            'account_number' => '123',
            'account_name' => 'Baru',
            'address' => 'Bandung',
            'stamp' => null,
        ])->assertRedirect();

        $this->assertSame('stamps/legacy.png', DB::table('company_profiles')->where('id', $profile->id)->value('stamp'));
    }

    /**
     * Meniru request browser (Inertia forceFormData): POST multipart + _method=put,
     * boolean dikirim sebagai "1"/"0", teks kosong sebagai "", file tidak dikirim bila tidak dipilih.
     */
    public function test_browser_style_multipart_payload_with_string_flags(): void
    {
        $profile = $this->makeProfile();
        $this->putGlobal([
            'signer_name' => 'Global',
            'stamp' => UploadedFile::fake()->image('g.png'),
        ])->assertSessionHasNoErrors();
        $this->putProfile($profile, [
            'signer_name' => 'Own',
            'signature' => UploadedFile::fake()->image('own.png'),
            'stamp' => UploadedFile::fake()->image('ownstamp.png'),
        ])->assertSessionHasNoErrors();
        $setting = $profile->fresh()->documentSetting;
        [$sig, $stamp] = [$setting->signature_path, $setting->stamp_path];

        // Simpan tanpa perubahan file: flag "0" tidak boleh menghapus apa pun; nama kosong -> null (mewarisi).
        $this->post(route('document-settings.update', $profile), [
            '_method' => 'put',
            'signer_name' => '',
            'signer_title' => '   ',
            'remove_signature' => '0',
            'remove_stamp' => '0',
        ])->assertSessionHasNoErrors();

        $setting->refresh();
        $this->assertNull($setting->signer_name);
        $this->assertNull($setting->signer_title);
        $this->assertSame($sig, $setting->signature_path);
        $this->assertSame($stamp, $setting->stamp_path);
        Storage::disk('public')->assertExists([$sig, $stamp]);
        $this->assertSame('Global', DocumentSignatory::forCompany($profile->fresh())['signer_name']);

        // "Kembalikan ke global" untuk cap saja: remove_stamp "1".
        $this->post(route('document-settings.update', $profile), [
            '_method' => 'put',
            'signer_name' => '',
            'signer_title' => '',
            'remove_signature' => '0',
            'remove_stamp' => '1',
        ])->assertSessionHasNoErrors();

        $setting->refresh();
        $this->assertNull($setting->stamp_path);
        $this->assertSame($sig, $setting->signature_path);
        Storage::disk('public')->assertMissing($stamp);
        $globalStamp = CompanyDocumentSetting::global()->stamp_path;
        $this->assertSame(
            Storage::disk('public')->path($globalStamp),
            DocumentSignatory::forCompany($profile->fresh())['stamp_abs_path']
        );
    }

    public function test_deleting_company_profile_removes_its_setting_and_unreferenced_files(): void
    {
        $profile = $this->makeProfile();
        $this->putProfile($profile, ['stamp' => UploadedFile::fake()->image('own.png')]);
        $path = $profile->fresh()->documentSetting->stamp_path;

        $this->delete(route('company-profiles.destroy', $profile))->assertRedirect();

        $this->assertDatabaseMissing('company_document_settings', ['company_profile_id' => $profile->id]);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_backfill_rerun_does_not_copy_files_again(): void
    {
        $this->makeOwnerWithSignature();
        Storage::disk('public')->put('stamps/a.png', 'stamp-a');
        Storage::disk('public')->put('stamps/b.png', 'stamp-b');
        $a = $this->makeProfile('A');
        $b = $this->makeProfile('B');
        DB::table('company_profiles')->where('id', $a->id)->update(['stamp' => 'stamps/a.png']);
        DB::table('company_profiles')->where('id', $b->id)->update(['stamp' => 'stamps/b.png']);
        CompanyDocumentSetting::query()->delete();

        $migration = require database_path('migrations/2026_12_11_000002_backfill_company_document_settings.php');
        $migration->up();
        $files = collect(Storage::disk('public')->allFiles('document-settings'))->sort()->values()->all();
        $rows = DB::table('company_document_settings')->orderBy('id')->get()->toArray();

        $migration->up();
        $migration->up();

        $this->assertCount(3, $files); // 1 TTD + 2 cap
        $this->assertSame($files, collect(Storage::disk('public')->allFiles('document-settings'))->sort()->values()->all());
        $this->assertEquals($rows, DB::table('company_document_settings')->orderBy('id')->get()->toArray());
    }

    public function test_seeded_roles_with_companies_permissions_match_expectation(): void
    {
        $this->seed(\Database\Seeders\RoleUserSeeder::class);

        $allowed = [];
        foreach (Role::with('permissions')->get() as $role) {
            $names = $role->permissions->pluck('name');
            $allowed[$role->name] = [$names->contains('companies.view'), $names->contains('companies.edit')];
        }

        $this->assertSame([true, true], $allowed['Owner']);
        $this->assertSame([true, true], $allowed['Manager']);
        $this->assertSame([true, true], $allowed['Admin']);
        foreach (['Finance', 'Designer', 'Purchasing', 'Kepala Produksi', 'Customer'] as $role) {
            $this->assertSame([false, false], $allowed[$role], $role);
        }
    }
}
