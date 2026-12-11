import { router } from '@inertiajs/react';
import * as React from 'react';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';

export interface ConfirmOptions {
    title?: string;
    description?: React.ReactNode;
    confirmText?: string;
    cancelText?: string;
    variant?: 'destructive' | 'default';
}

export interface PromptOptions extends ConfirmOptions {
    label?: string;
    placeholder?: string;
    minLength?: number;
}

type ConfirmFn = (options?: ConfirmOptions | string) => Promise<boolean>;
type PromptFn = (options?: PromptOptions) => Promise<string | null>;

const ConfirmContext = React.createContext<ConfirmFn | null>(null);
const PromptContext = React.createContext<PromptFn | null>(null);

interface PendingRequest {
    kind: 'confirm' | 'prompt';
    options: PromptOptions;
    resolve: (value: boolean | string | null) => void;
}

export function ConfirmDialogProvider({ children }: { children: React.ReactNode }) {
    const [pending, setPending] = React.useState<PendingRequest | null>(null);
    const [open, setOpen] = React.useState(false);
    const [text, setText] = React.useState('');
    const pendingRef = React.useRef<PendingRequest | null>(null);
    const cancelRef = React.useRef<HTMLButtonElement>(null);

    const cancelValue = (req: PendingRequest | null) => (req?.kind === 'prompt' ? null : false);

    const settle = React.useCallback((accepted: boolean, value?: string) => {
        const req = pendingRef.current;

        pendingRef.current = null;
        req?.resolve(accepted ? (req.kind === 'prompt' ? (value ?? '') : true) : cancelValue(req));
        setOpen(false);
    }, []);

    const cancel = React.useCallback(() => settle(false), [settle]);

    React.useEffect(() => {
        const off = router.on('navigate', cancel);

        return () => {
            off();
            cancel();
        };
    }, [cancel]);

    const enqueue = React.useCallback((kind: PendingRequest['kind'], options: PromptOptions) => {
        // Jika ada dialog yang masih terbuka, anggap dibatalkan.
        const prev = pendingRef.current;

        prev?.resolve(cancelValue(prev));

        return new Promise<boolean | string | null>((resolve) => {
            const entry: PendingRequest = { kind, options, resolve };

            pendingRef.current = entry;
            setText('');
            setPending(entry);
            setOpen(true);
        });
    }, []);

    const confirm = React.useCallback<ConfirmFn>(
        (options) => enqueue('confirm', typeof options === 'string' ? { description: options } : (options ?? {})) as Promise<boolean>,
        [enqueue],
    );
    const prompt = React.useCallback<PromptFn>((options) => enqueue('prompt', options ?? {}) as Promise<string | null>, [enqueue]);

    const options = pending?.options;
    const isPrompt = pending?.kind === 'prompt';
    const destructive = options?.variant === 'destructive';
    const minLength = options?.minLength ?? 0;
    const tooShort = isPrompt && text.trim().length < minLength;
    const showError = tooShort && text.length > 0;

    return (
        <ConfirmContext.Provider value={confirm}>
            <PromptContext.Provider value={prompt}>
                {children}
                <Dialog open={open} onOpenChange={(next) => !next && cancel()}>
                    <DialogContent
                        closeButton={false}
                        className="sm:max-w-md"
                        onOpenAutoFocus={(e) => {
                            e.preventDefault();

                            if (!isPrompt) {
                                cancelRef.current?.focus();
                            } else {
                                (e.currentTarget as HTMLElement).querySelector('textarea')?.focus();
                            }
                        }}
                    >
                        <DialogHeader>
                            <DialogTitle>{options?.title ?? 'Konfirmasi'}</DialogTitle>
                            <DialogDescription>
                                {options?.description ?? (isPrompt ? 'Isi data berikut untuk melanjutkan.' : 'Apakah Anda yakin ingin melanjutkan?')}
                            </DialogDescription>
                        </DialogHeader>
                        {isPrompt && (
                            <div className="grid gap-2">
                                {options?.label && <Label htmlFor="confirm-dialog-input">{options.label}</Label>}
                                <Textarea
                                    id="confirm-dialog-input"
                                    value={text}
                                    placeholder={options?.placeholder}
                                    onChange={(e) => setText(e.target.value)}
                                    aria-invalid={showError}
                                    rows={3}
                                />
                                {showError && <p className="text-sm text-destructive">Minimal {minLength} karakter.</p>}
                            </div>
                        )}
                        <DialogFooter>
                            <Button ref={cancelRef} type="button" variant="outline" onClick={cancel}>
                                {options?.cancelText ?? 'Batal'}
                            </Button>
                            <Button
                                type="button"
                                variant={destructive ? 'destructive' : 'default'}
                                disabled={tooShort}
                                onClick={() => settle(true, text)}
                            >
                                {options?.confirmText ?? (destructive ? 'Hapus' : 'Ya, lanjutkan')}
                            </Button>
                        </DialogFooter>
                    </DialogContent>
                </Dialog>
            </PromptContext.Provider>
        </ConfirmContext.Provider>
    );
}

export function useConfirm(): ConfirmFn {
    const ctx = React.useContext(ConfirmContext);

    if (!ctx) {
        throw new Error('useConfirm harus dipakai di dalam ConfirmDialogProvider');
    }

    return ctx;
}

export function usePrompt(): PromptFn {
    const ctx = React.useContext(PromptContext);

    if (!ctx) {
        throw new Error('usePrompt harus dipakai di dalam ConfirmDialogProvider');
    }

    return ctx;
}
