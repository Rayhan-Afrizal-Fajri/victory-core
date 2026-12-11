import { router } from "@inertiajs/react";
import { useState } from "react";
import { toast } from "sonner";
import { useConfirm } from '@/components/confirm-dialog';

type UseCrudOptions<T> = {
    deleteUrl?: (id: number) => string;
    entityName?: string;
    onDeleteSuccess?: () => void;
};

export function useCrud<T extends { id: number; name?: string }>({
    deleteUrl,
    entityName = 'Data',
    onDeleteSuccess,
}: UseCrudOptions<T> = {}) {
    const confirm = useConfirm();
    const [isFormOpen, setIsFormOpen] = useState(false);
    const [isDetailOpen, setIsDetailOpen] = useState(false);
    
    const [editingItem, setEditingItem] = useState<T | null>(null);
    const [selectedItem, setSelectedItem] = useState<T | null>(null);

    //create
    const openCreate = () => {
        setEditingItem(null);
        setIsFormOpen(true);
    };

    //edit
    const openEdit = (item: T) => {
        setEditingItem(item);
        setIsFormOpen(true);
    };

    //detail
    const openDetail = (item: T) => {
        setSelectedItem(item);
        setIsDetailOpen(true);
    };

    //close all
    const closeForm = () => {
        setIsFormOpen(false);
        setEditingItem(null);
    };

    const closeDetail = () => {
        setIsDetailOpen(false);
        setSelectedItem(null);
    };

    //delete
    const handleDelete = async (item: T) => {
        if (!deleteUrl) {
return;
}

        const confirmed = await confirm({
            title: `Hapus ${entityName}`,
            description: `Apakah yakin ingin menghapus ${entityName} "${item.name ?? item.id}"?`,
            variant: 'destructive',
        });

        if (!confirmed) {
return;
}

        router.delete(deleteUrl(item.id), {
            preserveScroll: true,
            onSuccess: () => {
                toast.success(`${entityName} berhasil dihapus`);
                onDeleteSuccess?.();
            },
        });
    };

    return {
        isFormOpen,
        isDetailOpen,

        editingItem,
        selectedItem,

        openCreate,
        openEdit,
        openDetail,

        closeForm,
        closeDetail,

        setIsFormOpen,
        setIsDetailOpen,
    }
}