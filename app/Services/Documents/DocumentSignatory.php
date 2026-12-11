<?php

namespace App\Services\Documents;

use App\Models\CompanyDocumentSetting;
use App\Models\CompanyProfile;
use Illuminate\Support\Facades\Storage;

/**
 * Satu sumber kebenaran untuk penandatangan, TTD, dan cap pada dokumen resmi
 * (Surat Penawaran, Invoice, Surat Jalan; PDF maupun DOCX).
 *
 * Per field: nilai milik company profile bila tidak null, selain itu nilai global,
 * selain itu null. Tidak ada fallback ke user/file lain.
 */
class DocumentSignatory
{
    /**
     * @return array{signer_name: ?string, signer_title: ?string, signature_abs_path: ?string, stamp_abs_path: ?string}
     */
    public static function forCompany(?CompanyProfile $profile): array
    {
        $global = CompanyDocumentSetting::global();
        $own = $profile
            ? CompanyDocumentSetting::query()->where('company_profile_id', $profile->id)->first()
            : null;

        $pick = fn (string $field) => self::filled($own?->{$field}) ? $own->{$field} : (self::filled($global?->{$field}) ? $global->{$field} : null);

        return [
            'signer_name' => $pick('signer_name'),
            'signer_title' => $pick('signer_title'),
            'signature_abs_path' => self::absolutePath($pick('signature_path')),
            'stamp_abs_path' => $own?->hide_stamp ? null : self::absolutePath($pick('stamp_path')),
        ];
    }

    private static function filled(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private static function absolutePath(?string $relative): ?string
    {
        if (! $relative) {
            return null;
        }

        $disk = Storage::disk('public');

        return $disk->exists($relative) ? $disk->path($relative) : null;
    }
}
