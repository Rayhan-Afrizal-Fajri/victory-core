<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const SIGNER_NAME = 'Victor Harlim, SE. MBA';

    private const SIGNER_TITLE = 'Direktur';

    /**
     * Isi pengaturan global dari data lama (TTD user Owner dan cap company profile).
     * File TIDAK dipakai bersama: sumber disalin ke document-settings/* sehingga
     * users.signature dan company_profiles.stamp tidak pernah berbagi file dengan setting.
     *
     * Cap: bila semua company profile yang punya cap memakai file yang sama, cap itu menjadi
     * cap global. Bila berbeda-beda, cap global dikosongkan dan tiap profil yang punya cap
     * mendapat override stamp_path sendiri (salinan).
     * Aman dijalankan ulang: baris yang sudah ada tidak ditimpa dan tidak menyalin file lagi.
     */
    public function up(): void
    {
        if (! Schema::hasTable('company_document_settings')) {
            return;
        }

        $now = now();

        $profilesWithStamp = collect();
        if (Schema::hasTable('company_profiles') && Schema::hasColumn('company_profiles', 'stamp')) {
            $profilesWithStamp = DB::table('company_profiles')
                ->whereNotNull('stamp')
                ->where('stamp', '!=', '')
                ->orderBy('id')
                ->get(['id', 'stamp']);
        }

        $distinctStamps = $profilesWithStamp->pluck('stamp')->unique()->values();
        $sharedStamp = $distinctStamps->count() === 1 ? $distinctStamps->first() : null;

        $ownerSignature = $this->ownerSignaturePath();
        $hasLegacyData = $ownerSignature !== null
            || (Schema::hasTable('company_profiles') && DB::table('company_profiles')->exists());

        // Instalasi kosong (tanpa company profile dan tanpa TTD owner) tidak perlu diisi.
        $globalExists = DB::table('company_document_settings')->whereNull('company_profile_id')->exists();

        if (! $globalExists && $hasLegacyData) {
            DB::table('company_document_settings')->insert([
                'company_profile_id' => null,
                'signer_name' => self::SIGNER_NAME,
                'signer_title' => self::SIGNER_TITLE,
                'signature_path' => $this->copyToSettings($ownerSignature, 'document-settings/signatures'),
                'stamp_path' => $this->copyToSettings($sharedStamp, 'document-settings/stamps'),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        if ($sharedStamp !== null) {
            return;
        }

        foreach ($profilesWithStamp as $profile) {
            $exists = DB::table('company_document_settings')
                ->where('company_profile_id', $profile->id)
                ->exists();

            if ($exists) {
                continue;
            }

            $copy = $this->copyToSettings($profile->stamp, 'document-settings/stamps');

            if ($copy !== null) {
                DB::table('company_document_settings')->insert([
                    'company_profile_id' => $profile->id,
                    'stamp_path' => $copy,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    /**
     * No-op: tabel dihapus oleh down() migrasi create (000001). Baris di sini bisa sudah
     * diisi/diubah admin, jadi tidak boleh dihapus saat rollback migrasi backfill saja.
     */
    public function down(): void
    {
        //
    }

    /**
     * Salin file di disk public ke folder setting dengan nama unik; null bila sumber kosong/tidak ada.
     */
    private function copyToSettings(?string $source, string $folder): ?string
    {
        if (! $source) {
            return null;
        }

        $disk = Storage::disk('public');

        if (! $disk->exists($source)) {
            return null;
        }

        $extension = pathinfo($source, PATHINFO_EXTENSION);
        $target = $folder.'/'.Str::random(40).($extension !== '' ? '.'.$extension : '');

        return $disk->copy($source, $target) ? $target : null;
    }

    private function ownerSignaturePath(): ?string
    {
        if (! Schema::hasTable('roles') || ! Schema::hasTable('model_has_roles') || ! Schema::hasColumn('users', 'signature')) {
            return null;
        }

        $signature = DB::table('users')
            ->join('model_has_roles', function ($join) {
                $join->on('model_has_roles.model_id', '=', 'users.id')
                    ->where('model_has_roles.model_type', '=', 'App\\Models\\User');
            })
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('roles.name', 'Owner')
            ->whereNotNull('users.signature')
            ->where('users.signature', '!=', '')
            ->orderBy('users.id')
            ->value('users.signature');

        return $signature ?: null;
    }
};
