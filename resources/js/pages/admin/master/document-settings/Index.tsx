import { Head, router, usePage } from '@inertiajs/react';
import { ChevronDown, ChevronRight, Trash2 } from 'lucide-react';
import { ReactNode, useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { useConfirm } from '@/components/confirm-dialog';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { useCan } from '@/hooks/use-can';
import AppLayout from '@/layouts/app-layout';

type SettingValues = {
  signer_name: string | null;
  signer_title: string | null;
  signature_url: string | null;
  stamp_url: string | null;
  hide_stamp?: boolean;
};

type ProfileItem = {
  id: number;
  company_name: string;
  setting: SettingValues | null;
};

type Props = {
  global: SettingValues | null;
  profiles: ProfileItem[];
};

const STAMP_HELP = 'Cap: PNG latar transparan, berisi cap saja (dipotong rapat). Jangan upload gambar blok TTD lengkap.';

function useObjectUrl(file: File | null): string | null {
  const url = useMemo(() => (file ? URL.createObjectURL(file) : null), [file]);
  useEffect(() => {
    return () => {
      if (url) URL.revokeObjectURL(url);
    };
  }, [url]);
  return url;
}

function SignaturePreview({
  name,
  title,
  signatureUrl,
  stampUrl,
  hideStamp = false,
}: {
  name: string;
  title: string;
  signatureUrl: string | null;
  stampUrl: string | null;
  hideStamp?: boolean;
}) {
  const hasAny = name || title || signatureUrl || stampUrl || hideStamp;
  if (!hasAny) {
    return <p className="text-xs text-slate-500">Belum ada pengaturan untuk dipratinjau.</p>;
  }
  return (
    <div className="inline-flex min-w-56 flex-col items-center rounded-lg border bg-white p-4 text-center">
      <div className="relative flex h-24 w-48 items-center justify-center">
        {stampUrl && !hideStamp && (
          <img
            src={stampUrl}
            alt="Pratinjau cap"
            className="absolute left-0 top-1/2 h-20 w-20 -translate-y-1/2 object-contain opacity-80"
            style={{ objectFit: 'contain' }}
          />
        )}
        {signatureUrl && (
          <img
            src={signatureUrl}
            alt="Pratinjau TTD"
            className="relative h-20 w-36 object-contain"
            style={{ objectFit: 'contain' }}
          />
        )}
      </div>
      <p className="mt-1 border-b border-slate-900 px-2 text-sm font-semibold text-slate-900">{name || ' '}</p>
      <p className="mt-1 text-xs text-slate-600">{title}</p>
    </div>
  );
}

function ImageField({
  label,
  accept,
  help,
  inputKey,
  currentUrl,
  fallbackUrl,
  isCompany,
  removed,
  newPreview,
  error,
  disabled = false,
  onPick,
  onRemove,
}: {
  label: string;
  accept: string;
  help?: string;
  inputKey: number;
  currentUrl: string | null;
  fallbackUrl: string | null;
  isCompany: boolean;
  removed: boolean;
  newPreview: string | null;
  error?: string;
  disabled?: boolean;
  onPick: (file: File | null) => void;
  onRemove: () => void;
}) {
  const shownOwn = newPreview ?? (removed ? null : currentUrl);
  const showFallback = isCompany && !shownOwn;
  const shown = shownOwn ?? (showFallback ? fallbackUrl : null);
  const canRemove = !removed && (newPreview !== null || currentUrl !== null);

  return (
    <div className="grid gap-2">
      <div className="flex items-center justify-between gap-2">
        <label className="text-sm font-medium text-slate-700">{label}</label>
        {isCompany && <Badge variant={shownOwn ? 'default' : 'secondary'}>{shownOwn ? 'Ditimpa' : 'Mengikuti global'}</Badge>}
      </div>
      <div className="flex h-24 items-center justify-center rounded-lg border bg-slate-50 p-2">
        {shown ? (
          <img
            src={shown}
            alt={`Pratinjau ${label}`}
            className={`h-full w-full object-contain ${showFallback ? 'opacity-50' : ''}`}
            style={{ objectFit: 'contain' }}
          />
        ) : (
          <span className="text-xs text-slate-400">Belum ada gambar</span>
        )}
      </div>
      <Input key={inputKey} type="file" accept={accept} disabled={disabled} onChange={(e) => onPick(e.target.files?.[0] ?? null)} />
      {help && <p className="text-xs text-slate-500">{help}</p>}
      {canRemove && !disabled && (
        <div>
          <Button type="button" variant="outline" size="sm" onClick={onRemove}>
            <Trash2 className="mr-1 size-4" /> {isCompany ? 'Kembalikan ke global' : `Hapus ${label}`}
          </Button>
        </div>
      )}
      <InputError message={error} />
    </div>
  );
}

function SettingsForm({
  initial,
  fallback,
  isCompany,
  submitUrl,
  successMessage,
  canEdit,
}: {
  initial: SettingValues | null;
  fallback: SettingValues | null;
  isCompany: boolean;
  submitUrl: string;
  successMessage: string;
  canEdit: boolean;
}) {
  const errors = usePage().props.errors as Record<string, string> | undefined;
  const confirm = useConfirm();
  const [name, setName] = useState(initial?.signer_name ?? '');
  const [title, setTitle] = useState(initial?.signer_title ?? '');
  const [signature, setSignature] = useState<File | null>(null);
  const [stamp, setStamp] = useState<File | null>(null);
  const [removeSignature, setRemoveSignature] = useState(false);
  const [removeStamp, setRemoveStamp] = useState(false);
  const [hideStamp, setHideStamp] = useState(initial?.hide_stamp ?? false);
  const [inputKey, setInputKey] = useState(0);
  const [processing, setProcessing] = useState(false);
  const [submitted, setSubmitted] = useState(false);

  const signaturePreview = useObjectUrl(signature);
  const stampPreview = useObjectUrl(stamp);

  const ownSignature = signaturePreview ?? (removeSignature ? null : (initial?.signature_url ?? null));
  const ownStamp = stampPreview ?? (removeStamp ? null : (initial?.stamp_url ?? null));
  const effSignature = ownSignature ?? (isCompany ? (fallback?.signature_url ?? null) : null);
  const effStamp = isCompany && hideStamp ? null : (ownStamp ?? (isCompany ? (fallback?.stamp_url ?? null) : null));
  const effName = name.trim() || (isCompany ? (fallback?.signer_name ?? '') : '');
  const effTitle = title.trim() || (isCompany ? (fallback?.signer_title ?? '') : '');

  const fieldError = (key: string) => (submitted ? errors?.[key] : undefined);

  const pick = (kind: 'signature' | 'stamp', file: File | null) => {
    if (kind === 'signature') {
      setSignature(file);
      if (file) setRemoveSignature(false);
    } else {
      setStamp(file);
      if (file) setRemoveStamp(false);
    }
  };

  const remove = async (kind: 'signature' | 'stamp') => {
    const label = kind === 'signature' ? 'TTD' : 'cap';
    const msg = isCompany
      ? `Kembalikan ${label} ke pengaturan global?`
      : `Hapus ${label}? Perubahan berlaku setelah klik Simpan.`;
    const ok = await confirm({
      title: isCompany ? `Kembalikan ${label}` : `Hapus ${label}`,
      description: msg,
      confirmText: isCompany ? 'Ya, kembalikan' : 'Hapus',
      variant: isCompany ? 'default' : 'destructive',
    });
    if (!ok) return;
    if (kind === 'signature') {
      setSignature(null);
      setRemoveSignature(true);
    } else {
      setStamp(null);
      setRemoveStamp(true);
      if (isCompany) {
        setHideStamp(false);
      }
    }
    setInputKey((k) => k + 1);
  };

  const submit = () => {
    const payload: Record<string, string | boolean | File> = {
      _method: 'put',
      signer_name: name.trim(),
      signer_title: title.trim(),
      remove_signature: removeSignature,
      remove_stamp: removeStamp,
    };

    if (isCompany) {
      payload.hide_stamp = hideStamp;
    }
    if (signature) payload.signature = signature;
    if (stamp) payload.stamp = stamp;

    setSubmitted(true);
    router.post(submitUrl, payload, {
      forceFormData: true,
      preserveScroll: true,
      onStart: () => setProcessing(true),
      onFinish: () => setProcessing(false),
      onSuccess: () => {
        setSignature(null);
        setStamp(null);
        setRemoveSignature(false);
        setRemoveStamp(false);
        setInputKey((k) => k + 1);
        setSubmitted(false);
        toast.success(successMessage);
      },
    });
  };

  return (
    <div className="grid gap-6 lg:grid-cols-[1fr_auto]">
      <div className="grid gap-4">
        <div className="grid gap-4 md:grid-cols-2">
          <div className="grid gap-2">
            <label className="text-sm font-medium text-slate-700">Nama Penandatangan</label>
            <Input
              value={name}
              placeholder={isCompany ? (fallback?.signer_name ?? '') : ''}
              disabled={!canEdit}
              onChange={(e) => setName(e.target.value)}
            />
            {isCompany && <p className="text-xs text-slate-500">{name.trim() ? 'Ditimpa' : 'Mengikuti global'} (kosongkan untuk mengikuti global)</p>}
            <InputError message={fieldError('signer_name')} />
          </div>
          <div className="grid gap-2">
            <label className="text-sm font-medium text-slate-700">Jabatan</label>
            <Input
              value={title}
              placeholder={isCompany ? (fallback?.signer_title ?? '') : ''}
              disabled={!canEdit}
              onChange={(e) => setTitle(e.target.value)}
            />
            {isCompany && <p className="text-xs text-slate-500">{title.trim() ? 'Ditimpa' : 'Mengikuti global'} (kosongkan untuk mengikuti global)</p>}
            <InputError message={fieldError('signer_title')} />
          </div>
        </div>

        <div className="grid gap-4 md:grid-cols-2">
          <ImageField
            label="TTD"
            accept="image/png,image/jpeg"
            help="Format PNG/JPG, maksimal 2MB."
            inputKey={inputKey}
            currentUrl={initial?.signature_url ?? null}
            fallbackUrl={fallback?.signature_url ?? null}
            isCompany={isCompany}
            removed={removeSignature}
            newPreview={signaturePreview}
            error={fieldError('signature')}
            disabled={!canEdit}
            onPick={(f) => pick('signature', f)}
            onRemove={() => remove('signature')}
          />
          {isCompany && hideStamp ? (
            <div className="grid content-start gap-2">
              <div className="flex items-center justify-between gap-2">
                <span className="text-sm font-medium text-slate-700">Cap</span>
                <Badge variant="secondary">Tanpa cap</Badge>
              </div>
              <div className="flex h-24 items-center justify-center rounded-lg border bg-slate-50 p-2">
                <span className="text-xs text-slate-400">Dokumen perusahaan ini tidak memakai cap</span>
              </div>
              {canEdit && (
                <div>
                  <Button type="button" variant="outline" size="sm" onClick={() => remove('stamp')}>
                    <Trash2 className="mr-1 size-4" /> Kembalikan ke global
                  </Button>
                </div>
              )}
            </div>
          ) : (
          <ImageField
            label="Cap"
            accept="image/png"
            help={`${STAMP_HELP} Maksimal 2MB.`}
            inputKey={inputKey}
            currentUrl={initial?.stamp_url ?? null}
            fallbackUrl={fallback?.stamp_url ?? null}
            isCompany={isCompany}
            removed={removeStamp}
            newPreview={stampPreview}
            error={fieldError('stamp')}
            disabled={!canEdit}
            onPick={(f) => pick('stamp', f)}
            onRemove={() => remove('stamp')}
          />
          )}
        </div>

        {isCompany && (
          <div className="flex items-center gap-2">
            <input
              id={`hide-stamp-${submitUrl}`}
              type="checkbox"
              className="size-4"
              checked={hideStamp}
              disabled={!canEdit}
              onChange={(e) => {
                setHideStamp(e.target.checked);

                if (e.target.checked) {
                  setStamp(null);
                  setInputKey((k) => k + 1);
                }
              }}
            />
            <label htmlFor={`hide-stamp-${submitUrl}`} className="text-sm text-slate-700">
              Tanpa cap untuk perusahaan ini
            </label>
          </div>
        )}
        <InputError message={fieldError('hide_stamp')} />

        <div className="flex items-center gap-3">
          <Button onClick={submit} disabled={processing || !canEdit}>
            {processing ? 'Menyimpan...' : 'Simpan'}
          </Button>
          {!canEdit && <p className="text-xs text-slate-500">Anda hanya dapat melihat pengaturan ini</p>}
        </div>
      </div>

      <div className="grid content-start gap-2">
        <p className="text-sm font-medium text-slate-700">Pratinjau blok TTD{isCompany ? ' (nilai efektif)' : ''}</p>
        <SignaturePreview name={effName} title={effTitle} signatureUrl={effSignature} stampUrl={effStamp} hideStamp={isCompany && hideStamp} />
      </div>
    </div>
  );
}

function CompanyCard({ profile, global, canEdit }: { profile: ProfileItem; global: SettingValues | null; canEdit: boolean }) {
  const [open, setOpen] = useState(false);
  const s = profile.setting;
  const overrideCount = [s?.signer_name, s?.signer_title, s?.signature_url, s?.stamp_url, s?.hide_stamp].filter(Boolean).length;

  return (
    <Card>
      <CardContent className="space-y-4 pt-6">
        <button
          type="button"
          className="flex w-full items-center justify-between gap-2 text-left"
          aria-expanded={open}
          onClick={() => setOpen((o) => !o)}
        >
          <span className="flex items-center gap-2 font-medium text-slate-900">
            {open ? <ChevronDown className="size-4" /> : <ChevronRight className="size-4" />}
            {profile.company_name}
          </span>
          <Badge variant={overrideCount > 0 ? 'default' : 'secondary'}>
            {overrideCount > 0 ? `${overrideCount} ditimpa` : 'Mengikuti global'}
          </Badge>
        </button>
        {open && (
          <SettingsForm
            initial={s}
            fallback={global}
            isCompany
            canEdit={canEdit}
            submitUrl={route('document-settings.update', profile.id)}
            successMessage={`Penyesuaian ${profile.company_name} berhasil disimpan`}
          />
        )}
      </CardContent>
    </Card>
  );
}

export default function Index({ global, profiles }: Props) {
  const canEdit = useCan()('companies.edit');

  return (
    <>
      <Head title="Pengaturan Dokumen" />
      <div className="space-y-6">
        <div className="space-y-2">
          <p className="text-xs font-semibold uppercase tracking-[0.3em] text-slate-500">Master Data</p>
          <h1 className="text-3xl font-semibold tracking-tight text-slate-900">Pengaturan Dokumen</h1>
          <p className="max-w-2xl text-sm leading-6 text-slate-500">
            Atur TTD, nama penandatangan, jabatan, dan cap yang tampil pada dokumen.
          </p>
        </div>

        <Card>
          <CardContent className="space-y-4 pt-6">
            <h2 className="text-lg font-semibold text-slate-900">Pengaturan Global (berlaku untuk semua perusahaan)</h2>
            <SettingsForm
              initial={global}
              fallback={null}
              isCompany={false}
              canEdit={canEdit}
              submitUrl={route('document-settings.global.update')}
              successMessage="Pengaturan global berhasil disimpan"
            />
          </CardContent>
        </Card>

        <div className="space-y-3">
          <h2 className="text-lg font-semibold text-slate-900">Penyesuaian per perusahaan</h2>
          <p className="text-sm text-slate-500">
            Isi hanya yang berbeda dari pengaturan global. Kolom yang kosong akan mengikuti global.
          </p>
          {profiles.length === 0 ? (
            <p className="text-sm text-slate-500">Belum ada company profile.</p>
          ) : (
            profiles.map((profile) => <CompanyCard key={profile.id} profile={profile} global={global} canEdit={canEdit} />)
          )}
        </div>
      </div>
    </>
  );
}

Index.layout = (page: ReactNode) => (
  <AppLayout
    title=""
    description=""
    information=""
    breadcrumbs={[
      {
        title: 'Pengaturan Dokumen',
        href: '',
      },
    ]}
  >
    {page}
  </AppLayout>
);
