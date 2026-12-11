import { useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { AlertCircle, Edit, FileDown, FilePlus2, Link2, Printer, Trash2, Undo2 } from 'lucide-react';
import { toast } from 'sonner';

import { useConfirm, usePrompt } from '@/components/confirm-dialog';
import { DataTable } from '@/components/data-table';
import type { DataTableColumn } from '@/components/data-table';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import SectionCard from '@/pages/admin/job-tickets/components/SectionCard';
import QuotationDraftDialog from '@/components/quotations/quotation-draft-dialog';
import { useCan } from '@/hooks/use-can';
import formatRupiah from '@/components/ui/format-rupiah';
import { Label } from '../ui/label';

type Props = {
    job: any;
    quotations: any[];
};

const statusClass: Record<string, string> = {
    draft: 'bg-amber-100 text-amber-800',
    sent: 'bg-blue-100 text-blue-800',
    approved: 'bg-emerald-100 text-emerald-800',
    rejected: 'bg-red-100 text-red-800',
    expired: 'bg-slate-200 text-slate-700',
};

function QuotationManagementSection({ job, quotations }: Props) {
    const can = useCan();
    const confirm = useConfirm();
    const prompt = usePrompt();
    const [createOpen, setCreateOpen] = useState(false);
    const [editingQuotation, setEditingQuotation] = useState<any | null>(null);
    const [attachOpen, setAttachOpen] = useState(false);
    const [selectedDraft, setSelectedDraft] = useState<any | null>(null);
    const attachForm = useForm({ items: [] as Array<{ id: number; pesanan_id: number | null }> });
    const companyProfileId = job.company_profile_id || job.company_profile?.id;
    const companyProfiles = job.available_company_profiles?.length
        ? job.available_company_profiles
        : companyProfileId ? [{
            id: companyProfileId,
            name: job.company_profile.company_name,
            type: job.company_profile.company_type,
            tax_percentage: job.company_profile.tax_percentage,
        }] : [];

    const orders = (job.orders || []) as any[];
    const hasOrders = orders.length > 0;
    const unLockedBomOrders = orders.filter((order: any) => !order.workflow_status?.design_specs_completed);
    const unPricedOrders = orders.filter(
        (order: any) => !order.workflow_status?.price_approved || Number(order.price_per_piece ?? order.harga_jual_per_pcs ?? 0) <= 0
    );
    const allBomLocked = hasOrders && unLockedBomOrders.length === 0;
    const allCostingSet = hasOrders && unPricedOrders.length === 0;
    const canProceedWithQuotation = allBomLocked && allCostingSet;

    const disabledReasons: string[] = [];
    if (!allBomLocked) {
        const names = unLockedBomOrders.map((o) => o.requested_product_name || o.product_name || `Pesanan #${o.id}`).join(', ');
        disabledReasons.push(`BOM belum dikunci pada tab Desain (${names})`);
    }
    if (!allCostingSet) {
        const names = unPricedOrders.map((o) => o.requested_product_name || o.product_name || `Pesanan #${o.id}`).join(', ');
        disabledReasons.push(`Harga jual belum ditentukan pada tab Costing (${names})`);
    }
    const disabledReasonText = disabledReasons.join(' dan ');

    const openAttachDraft = (draft: any) => {
        if (!canProceedWithQuotation) {
            toast.error(`Tidak dapat menghubungkan quotation draft: ${disabledReasonText}`);
            return;
        }

        const mappings = (draft.items || []).map((item: any) => {
            const matchingOrders = (job.orders || []).filter((order: any) =>
                String(order.requested_product_name || order.product_name || '').trim().toLowerCase()
                === String(item.item_name || '').trim().toLowerCase()
            );

            return {
                id: item.id,
                pesanan_id: item.pesanan_id || (matchingOrders.length === 1 ? matchingOrders[0].id : null),
            };
        });

        setSelectedDraft(draft);
        attachForm.setData('items', mappings);
        setCreateOpen(false);
    };

    const closeAttach = () => {
        setAttachOpen(false);
        setSelectedDraft(null);
        attachForm.reset();
    };

    const submitAttach = (event: React.FormEvent) => {
        event.preventDefault();
        if (!selectedDraft) return;
        if (attachForm.data.items.some((item) => !item.pesanan_id)) {
            toast.error('Pilih pesanan untuk setiap item quotation terlebih dahulu.');
            return;
        }

        attachForm.post(`/purchase-orders/${job.id}/quotations/${selectedDraft.id}/attach`, {
            preserveScroll: true,
            onSuccess: () => {
                toast.success('Quotation draft berhasil dihubungkan ke PO.');
                setAttachOpen(false);
                setSelectedDraft(null);
                attachForm.reset();
            },
            onError: (errors) => toast.error(Object.values(errors)[0] as string || 'Gagal menghubungkan draft ke PO.'),
        });
    };

    const deleteQuotation = async (quotation: any) => {
        if (!(await confirm({ title: 'Hapus Quotation', description: `Hapus quotation ${quotation.quotation_number}?`, variant: 'destructive' }))) return;
        router.delete(`/quotations/${quotation.id}`, {
            preserveScroll: true,
            onSuccess: () => toast.success('Quotation berhasil dihapus.'),
        });
    };

    const approveQuotation = (quotation: any) => {
        if (!canProceedWithQuotation) {
            toast.error(`Quotation tidak dapat disetujui: ${disabledReasonText}`);
            return;
        }

        router.patch(`/quotations/${quotation.id}/approve`, {
            approved_by_name: job.customer?.name || job.customer?.company || '',
        }, {
            preserveScroll: true,
            onSuccess: () => toast.success('Quotation disetujui.'),
            onError: (err) => toast.error(Object.values(err)[0] as string || 'Gagal menyetujui quotation. Pastikan seluruh data lengkap.'),
        });
    };

    const undoApproval = async (quotation: any) => {
        const reason = await prompt({
            title: 'Batalkan Approval Quotation',
            description: 'Alasan membatalkan approval quotation (minimal 5 karakter).',
            label: 'Alasan',
            minLength: 5,
            confirmText: 'Batalkan Approval',
            variant: 'destructive',
        });

        if (!reason || reason.trim().length < 5) return;

        router.patch(`/quotations/${quotation.id}/undo-approve`, { reason }, {
            preserveScroll: true,
            onSuccess: () => toast.success('Approval quotation dibatalkan.'),
            onError: (errors) => toast.error(Object.values(errors)[0] as string || 'Gagal membatalkan approval.'),
        });
    };

    const columns: DataTableColumn<any>[] = [
        {
            header: 'Nomor Quotation',
            accessor: 'quotation_number',
            cell: (row) => <span className="font-medium text-foreground">{row.quotation_number}</span>,
        },
        {
            header: 'Tanggal',
            accessor: 'created_at',
            cell: (row) => row.created_at ? String(row.created_at).slice(0, 10) : '-',
        },
        {
            header: 'Item',
            accessor: 'items',
            sortable: false,
            cell: (row) => (
                <div className="max-w-56">
                    <p className="truncate">{row.items?.[0]?.item_name || '-'}</p>
                    {row.items?.length > 1 && <p className="text-xs text-slate-500">+{row.items.length - 1} item lainnya</p>}
                </div>
            ),
        },
        {
            header: 'Berlaku Sampai',
            accessor: 'valid_until',
            cell: (row) => row.valid_until ? String(row.valid_until).slice(0, 10) : '-',
        },
        {
            header: 'Total & DP',
            accessor: 'grand_total',
            cell: (row) => {
                const total = Number(row.grand_total || 0);
                const dpPct =
                    row.dp_percentage !== null && row.dp_percentage !== undefined
                        ? Number(row.dp_percentage)
                        : 50;
                const dpNominal = Math.round(total * (dpPct / 100));

                return (
                    <div>
                        <span className="font-semibold text-foreground">{formatRupiah(total)}</span>
                        <p
                            className={`text-[11px] font-medium ${
                                dpPct === 0
                                    ? 'text-emerald-700 dark:text-emerald-300'
                                    : 'text-primary dark:text-blue-300'
                            }`}
                        >
                            {dpPct === 0
                                ? 'Tanpa DP (0%) · Pelunasan 100%'
                                : `DP (${dpPct}%): ${formatRupiah(dpNominal)}`}
                        </p>
                    </div>
                );
            },
        },
        {
            header: 'Status',
            accessor: 'status',
            cell: (row) => (
                <div className="flex flex-col gap-1 items-start">
                    <Badge className={statusClass[row.status] || statusClass.draft}>{row.status || 'draft'}</Badge>
                    {row.status === 'draft' && !canProceedWithQuotation && (
                        <span className="text-[10px] text-amber-700 font-medium">
                            Approval dinonaktifkan
                        </span>
                    )}
                </div>
            ),
        },
        {
            header: 'Aksi',
            accessor: 'id',
            sortable: false,
            className: 'min-w-[220px]',
            cell: (row) => (
                <div className="flex flex-wrap items-center gap-1">
                    <Button type="button" variant="outline" size="icon" title="Cetak quotation" onClick={() => window.open(`/quotations/${row.id}/print`, '_blank', 'noopener,noreferrer')}>
                        <Printer className="size-4" />
                    </Button>
                    <Button type="button" variant="outline" size="icon" title="Unduh Word (.docx)" onClick={() => window.open(`/quotations/${row.id}/export-word`, '_blank', 'noopener,noreferrer')}>
                        <FileDown className="size-4" />
                    </Button>
                    {row.status !== 'approved' && (
                        <Button type="button" variant="outline" size="icon" title="Edit quotation" onClick={() => setEditingQuotation(row)}>
                            <Edit className="size-4" />
                        </Button>
                    )}
                    {row.status === 'draft' && can('quotation.approve') && (
                        <Button
                            type="button"
                            size="sm"
                            disabled={!canProceedWithQuotation}
                            title={!canProceedWithQuotation ? `Approval belum dapat dilakukan: ${disabledReasonText}` : 'Approve quotation'}
                            className={!canProceedWithQuotation ? 'opacity-50 cursor-not-allowed' : ''}
                            onClick={() => approveQuotation(row)}
                        >
                            Approve
                        </Button>
                    )}
                    {row.status === 'approved' && can('quotation.approve') && (
                        <Button type="button" variant="outline" size="icon" title="Undo approval" onClick={() => undoApproval(row)}>
                            <Undo2 className="size-4" />
                        </Button>
                    )}
                    {row.status !== 'approved' && can('quotation.generate') && (
                        <Button type="button" variant="ghost" size="icon" title="Hapus quotation" onClick={() => deleteQuotation(row)}>
                            <Trash2 className="size-4 text-red-600" />
                        </Button>
                    )}
                </div>
            ),
        },
    ];

    return (
        <>
            <SectionCard title="Surat Penawaran / Quotation">
                {!canProceedWithQuotation && (
                    <div className="mb-4 rounded-xl border border-amber-200 dark:border-amber-800 bg-amber-50/80 dark:bg-amber-950/40 p-4 text-amber-900 dark:text-amber-200 shadow-sm">
                        <div className="flex items-start gap-3">
                            <AlertCircle className="size-5 shrink-0 text-amber-600 mt-0.5" />
                            <div className="space-y-1">
                                <p className="font-semibold text-amber-900 dark:text-amber-200">
                                    {quotations.some((q) => q.status === 'draft')
                                        ? 'Persetujuan (Approval) & Pembuatan Surat Penawaran Dinonaktifkan'
                                        : 'Pembuatan Surat Penawaran Dinonaktifkan'}
                                </p>
                                <p className="text-xs text-amber-800 leading-relaxed">
                                    Tombol buat surat penawaran dan persetujuan (approval) dinonaktifkan karena persyaratan workflow berikut belum lengkap:
                                </p>
                                <ul className="list-disc list-inside text-xs text-amber-800 space-y-0.5 mt-1 font-medium">
                                    {!allBomLocked && (
                                        <li>
                                            BOM belum dikunci pada tab <strong>Desain</strong> ({unLockedBomOrders.map(o => o.requested_product_name || o.product_name || `Pesanan #${o.id}`).join(', ')})
                                        </li>
                                    )}
                                    {!allCostingSet && (
                                        <li>
                                            Harga jual belum ditentukan pada tab <strong>Costing</strong> ({unPricedOrders.map(o => o.requested_product_name || o.product_name || `Pesanan #${o.id}`).join(', ')})
                                        </li>
                                    )}
                                </ul>
                                <p className="text-[11px] text-amber-700 mt-1 italic">
                                    Kunci BOM di tab Desain dan tentukan harga jual di tab Costing untuk setiap produk agar proses penawaran dapat dilanjutkan.
                                </p>
                            </div>
                        </div>
                    </div>
                )}
                <div className="mb-4 flex flex-wrap justify-end gap-2">
                    {can('quotation.generate') && (
                        <Button
                            type="button"
                            onClick={() => setCreateOpen(true)}
                            disabled={!canProceedWithQuotation}
                            title={!canProceedWithQuotation ? `Pembuatan penawaran belum tersedia: ${disabledReasonText}` : undefined}
                            className={!canProceedWithQuotation ? 'opacity-50 cursor-not-allowed' : ''}
                        >
                            <FilePlus2 className="mr-2 size-4" /> Buat Quotation
                        </Button>
                    )}
                    {can('quotation.generate') && job.available_draft_quotations?.length > 0 && (
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setAttachOpen(true)}
                            disabled={!canProceedWithQuotation}
                            title={!canProceedWithQuotation ? `Pilih draft belum tersedia: ${disabledReasonText}` : undefined}
                            className={!canProceedWithQuotation ? 'opacity-50 cursor-not-allowed' : ''}
                        >
                            <Link2 className="mr-2 size-4" /> Pilih Quotation Draft
                        </Button>
                    )}
                </div>
                <DataTable
                    columns={columns}
                    data={quotations}
                    searchKeys={['quotation_number', 'status']}
                    searchPlaceholder="Cari nomor quotation atau status..."
                    emptyText="Belum ada quotation pada PO ini. Buat baru atau hubungkan draft yang tersedia."
                    pageSize={8}
                />
            </SectionCard>

            <QuotationDraftDialog
                open={createOpen || Boolean(editingQuotation)}
                onOpenChange={(open) => {
                    if (!open) {
                        setCreateOpen(false);
                        setEditingQuotation(null);
                    }
                }}
                customers={[]}
                companyProfiles={companyProfiles}
                eligibleJobTickets={[]}
                initialJobTicket={editingQuotation ? null : job}
                quotation={editingQuotation}
            />

            <Dialog open={attachOpen} onOpenChange={(open) => !open && closeAttach()}>
                <DialogContent className="max-h-[90vh] max-w-3xl overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle>Pilih Quotation Draft</DialogTitle>
                        <DialogDescription>
                            Pilih quotation draft milik customer yang sama dan petakan setiap item ke pesanan pada PO ini.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2">
                        <Label>Pilih Draft</Label>
                        <Select value={selectedDraft ? String(selectedDraft.id) : ''} onValueChange={(value) => {
                            const draft = job.available_draft_quotations.find((row: any) => String(row.id) === value);
                            if (draft) openAttachDraft(draft);
                        }}>
                            <SelectTrigger><SelectValue placeholder="Pilih nomor quotation draft" /></SelectTrigger>
                            <SelectContent>
                                {job.available_draft_quotations.map((draft: any) => {
                                    const draftDpPct =
                                        draft.dp_percentage !== null && draft.dp_percentage !== undefined
                                            ? Number(draft.dp_percentage)
                                            : 50;
                                    return (
                                        <SelectItem key={draft.id} value={String(draft.id)}>
                                            {draft.quotation_number} · {formatRupiah(draft.grand_total || 0)} (
                                            {draftDpPct === 0 ? 'Tanpa DP 0%' : `DP ${draftDpPct}%`})
                                        </SelectItem>
                                    );
                                })}
                            </SelectContent>
                        </Select>
                    </div>
                    {selectedDraft && (() => {
                        const selectedDpPct =
                            selectedDraft.dp_percentage !== null && selectedDraft.dp_percentage !== undefined
                                ? Number(selectedDraft.dp_percentage)
                                : 50;
                        const selectedTotal = Number(selectedDraft.grand_total || 0);
                        const selectedDpNominal = Math.round(selectedTotal * (selectedDpPct / 100));

                        return (
                            <form onSubmit={submitAttach} className="space-y-4">
                                <div className="rounded-md border bg-slate-50 p-3">
                                    <p className="font-semibold">{selectedDraft.quotation_number}</p>
                                    <p className="text-sm text-slate-600">
                                        Total: {formatRupiah(selectedTotal)} ·{' '}
                                        {selectedDpPct === 0
                                            ? 'Tanpa DP (0%) · Pelunasan 100%'
                                            : `DP (${selectedDpPct}%): ${formatRupiah(selectedDpNominal)}`}
                                    </p>
                                </div>
                            {selectedDraft.items.map((item: any, index: number) => (
                                <div key={item.id} className="grid gap-3 sm:grid-cols-2 sm:items-center">
                                    <div>
                                        <p className="font-medium">{item.item_name}</p>
                                        <p className="text-xs text-slate-500">Qty {item.quantity} · {formatRupiah(item.price_per_pcs || 0)} / pcs</p>
                                    </div>
                                    <Select
                                        value={attachForm.data.items[index]?.pesanan_id ? String(attachForm.data.items[index].pesanan_id) : ''}
                                        onValueChange={(value) => {
                                            const mappings = [...attachForm.data.items];
                                            mappings[index] = { ...mappings[index], pesanan_id: Number(value) };
                                            attachForm.setData('items', mappings);
                                        }}
                                    >
                                        <SelectTrigger><SelectValue placeholder="Pilih pesanan PO" /></SelectTrigger>
                                        <SelectContent>
                                            {job.orders.map((order: any) => (
                                                <SelectItem key={order.id} value={String(order.id)}>
                                                    {order.requested_product_name || order.product_name}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </div>
                            ))}
                            <div className="flex justify-end gap-2 border-t pt-4">
                                <Button type="button" variant="outline" onClick={closeAttach}>Batal</Button>
                                <Button type="submit" disabled={attachForm.processing}>Hubungkan ke PO</Button>
                            </div>
                        </form>
                        );
                    })()}
                </DialogContent>
            </Dialog>
        </>
    );
}

export default QuotationManagementSection;