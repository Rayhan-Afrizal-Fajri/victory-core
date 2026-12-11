<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Pengaturan dokumen resmi (TTD, penandatangan, cap).
 * company_profile_id NULL = pengaturan global (maksimal satu baris, dijaga di kode);
 * baris per company profile hanya menimpa field yang tidak null.
 * hide_stamp (hanya bermakna pada baris per company): dokumen company itu tanpa cap
 * walau global punya.
 */
class CompanyDocumentSetting extends Model
{
    protected $fillable = [
        'company_profile_id',
        'signer_name',
        'signer_title',
        'signature_path',
        'stamp_path',
        'hide_stamp',
    ];

    protected function casts(): array
    {
        return ['hide_stamp' => 'boolean'];
    }

    protected $appends = ['signature_url', 'stamp_url'];

    public function companyProfile(): BelongsTo
    {
        return $this->belongsTo(CompanyProfile::class);
    }

    public static function global(): ?self
    {
        return static::query()->whereNull('company_profile_id')->orderBy('id')->first();
    }

    public function getSignatureUrlAttribute(): ?string
    {
        return $this->signature_path ? Storage::disk('public')->url($this->signature_path) : null;
    }

    public function getStampUrlAttribute(): ?string
    {
        return $this->stamp_path ? Storage::disk('public')->url($this->stamp_path) : null;
    }

    /**
     * Hapus file di disk public hanya bila tidak lagi direferensikan oleh
     * setting lain, users.signature, maupun kolom lama company_profiles.stamp.
     */
    public static function deleteFileIfUnreferenced(?string $path): void
    {
        if (! $path) {
            return;
        }

        $referenced = static::query()
            ->where(fn ($q) => $q->where('signature_path', $path)->orWhere('stamp_path', $path))
            ->exists()
            || DB::table('users')->where('signature', $path)->exists()
            || DB::table('company_profiles')->where('stamp', $path)->exists();

        if (! $referenced && Storage::disk('public')->exists($path)) {
            Storage::disk('public')->delete($path);
        }
    }
}
