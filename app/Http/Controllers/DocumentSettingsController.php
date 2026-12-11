<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateDocumentSettingRequest;
use App\Models\CompanyDocumentSetting;
use App\Models\CompanyProfile;
use Inertia\Inertia;

class DocumentSettingsController extends Controller
{
    public function index()
    {
        abort_unless(auth()->user()?->can('companies.view'), 403);

        $profiles = CompanyProfile::query()
            ->with('documentSetting')
            ->orderBy('id')
            ->get()
            ->map(fn (CompanyProfile $profile) => [
                'id' => $profile->id,
                'company_name' => $profile->company_name,
                'setting' => $this->present($profile->documentSetting),
            ]);

        return Inertia::render('admin/master/document-settings/Index', [
            'global' => $this->present(CompanyDocumentSetting::global()),
            'profiles' => $profiles,
        ]);
    }

    public function updateGlobal(UpdateDocumentSettingRequest $request)
    {
        $setting = CompanyDocumentSetting::global() ?? new CompanyDocumentSetting(['company_profile_id' => null]);

        $this->apply($request, $setting, false);

        return back()->with('success', 'Pengaturan dokumen global berhasil disimpan.');
    }

    public function update(UpdateDocumentSettingRequest $request, CompanyProfile $companyProfile)
    {
        $setting = CompanyDocumentSetting::query()
            ->where('company_profile_id', $companyProfile->id)
            ->first() ?? new CompanyDocumentSetting(['company_profile_id' => $companyProfile->id]);

        $this->apply($request, $setting, true);

        return back()->with('success', 'Pengaturan dokumen berhasil disimpan.');
    }

    /**
     * Teks: kosong = null (pada per-company berarti mewarisi global).
     * File: hanya berubah bila ada file baru atau flag remove_* = true.
     * hide_stamp: hanya per company, hanya berubah bila dikirim; endpoint global mengabaikannya.
     */
    private function apply(UpdateDocumentSettingRequest $request, CompanyDocumentSetting $setting, bool $perCompany): void
    {
        $validated = $request->validated();
        $oldPaths = [];

        foreach (['signer_name', 'signer_title'] as $field) {
            if (array_key_exists($field, $validated)) {
                $value = is_string($validated[$field]) ? trim($validated[$field]) : null;
                $setting->{$field} = $value === '' ? null : $value;
            }
        }

        $files = [
            'signature' => ['column' => 'signature_path', 'folder' => 'document-settings/signatures'],
            'stamp' => ['column' => 'stamp_path', 'folder' => 'document-settings/stamps'],
        ];

        foreach ($files as $input => $meta) {
            $column = $meta['column'];

            if ($request->hasFile($input)) {
                $oldPaths[] = $setting->{$column};
                $setting->{$column} = $request->file($input)->store($meta['folder'], 'public');
            } elseif ($request->boolean('remove_'.$input)) {
                $oldPaths[] = $setting->{$column};
                $setting->{$column} = null;
            }
        }

        if ($perCompany && $request->filled('hide_stamp')) {
            $setting->hide_stamp = $request->boolean('hide_stamp');
        }

        $setting->save();

        foreach (array_unique(array_filter($oldPaths)) as $oldPath) {
            CompanyDocumentSetting::deleteFileIfUnreferenced($oldPath);
        }
    }

    private function present(?CompanyDocumentSetting $setting): ?array
    {
        if (! $setting) {
            return null;
        }

        return [
            'signer_name' => $setting->signer_name,
            'signer_title' => $setting->signer_title,
            'signature_url' => $setting->signature_url,
            'stamp_url' => $setting->stamp_url,
            'hide_stamp' => (bool) $setting->hide_stamp,
        ];
    }
}
