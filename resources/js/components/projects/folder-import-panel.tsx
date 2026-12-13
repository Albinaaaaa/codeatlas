import { router, usePage, usePoll } from '@inertiajs/react';
import { FolderOpen, Upload } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { useTranslations } from '@/hooks/use-translations';
import {
    ImportError,
    prepareFolder,
    request,
    transfer,
} from '@/lib/folder-import';
import type { Options, Preview, Recovery } from '@/lib/folder-import';
import type { UploadedSource } from '@/types/local-project-source';

export default function FolderImportPanel({
    projectId,
    options,
    source,
    onBusyChange,
}: {
    projectId: number;
    options: Options;
    source: UploadedSource | null;
    onBusyChange?: (busy: boolean) => void;
}) {
    const { t } = useTranslations();
    const user = usePage().props.auth.user;
    const storageKey = 'codeatlas.upload.' + user.id + '.' + projectId;
    const [saved, setSaved] = useState<Recovery | null>(() => {
        try {
            return JSON.parse(sessionStorage.getItem(storageKey) ?? 'null');
        } catch {
            return null;
        }
    });
    const [preview, setPreview] = useState<Preview | null>(null);
    const [busy, setBusy] = useState('');
    useEffect(() => {
        onBusyChange?.(busy !== '');
    }, [busy, onBusyChange]);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [ack, setAck] = useState({ files: 0, bytes: 0 });
    const [confirmDisconnect, setConfirmDisconnect] = useState(false);
    const locked = useRef(false);
    const paused = useRef(false);
    const input = useRef<HTMLInputElement>(null);
    const label = (key: string) => t('projects.import.' + key);
    const indexing =
        source?.scan.status === 'pending' || source?.scan.status === 'running';
    const { start, stop } = usePoll(
        2000,
        {
            only: ['project'],
            onSuccess: (page) => {
                const active = (
                    page.props.project as { source: UploadedSource | null }
                ).source;

                if (
                    active?.type !== 'uploaded_directory' ||
                    active.run_id !== source?.run_id ||
                    !['pending', 'running'].includes(active.scan.status)
                ) {
                    stop();
                    router.reload();
                }
            },
        },
        { autoStart: false },
    );
    useEffect(() => {
        if (indexing) {
            start();
        }

        return stop;
    }, [indexing, start, stop]);
    useEffect(
        () => () => {
            paused.current = true;
        },
        [],
    );
    function persist(value: Recovery | null) {
        setSaved(value);

        if (value) {
            sessionStorage.setItem(storageKey, JSON.stringify(value));
        } else {
            sessionStorage.removeItem(storageKey);
        }
    }
    async function action(kind: string, work: () => Promise<void>) {
        if (locked.current) {
            return;
        }

        locked.current = true;
        paused.current = false;
        setBusy(kind);
        setError('');
        setNotice('');

        try {
            await work();
        } catch (e) {
            const code = e instanceof ImportError ? e.code : 'unexpected';
            const key = 'projects.import.' + code;
            setError(
                (t(key) === key ? label('unexpected') : t(key)) +
                    (e instanceof ImportError && e.detail
                        ? ' ' + e.detail
                        : ''),
            );
        } finally {
            locked.current = false;
            setBusy('');
        }
    }
    async function send(cancel: boolean) {
        if (!preview) {
            return;
        }

        await action(cancel ? 'cancel' : 'transfer', async () => {
            const session = saved ?? {
                signature: preview.signature,
                key: crypto.randomUUID(),
            };

            if (!saved) {
                persist(session);
            }

            const result = await transfer(
                options,
                preview,
                session,
                persist,
                (p) => {
                    setAck({
                        files: p.received.length,
                        bytes: p.received.reduce(
                            (n, i) => n + preview.manifest[i].size,
                            0,
                        ),
                    });
                    setNotice(label(p.state));
                },
                cancel,
                request,
                () => paused.current,
            );

            if (cancel && result === 'published') {
                setNotice(label('alreadyPublished'));
                router.reload();

                return;
            }

            persist(null);
            setPreview(null);
            setNotice(label(result));

            if (result === 'published') {
                router.reload();
            }
        });
    }
    const l = options.limits;

    return (
        <Card>
            <CardHeader>
                <CardTitle>{label('title')}</CardTitle>
            </CardHeader>
            <CardContent className="space-y-3">
                {source && (
                    <div className="space-y-2">
                        <p>
                            {label('folder')}: <strong>{source.folder}</strong>
                        </p>
                        <p className="break-all">
                            {t('projects.scan.revision')}:{' '}
                            {source.scan.revision}
                        </p>
                        <p role="status">
                            {label('index')}:{' '}
                            {t('projects.scan.status.' + source.scan.status)}
                        </p>
                        {source.scan.failure_reason && (
                            <p role="alert">{source.scan.failure_reason}</p>
                        )}
                        <Button
                            variant="outline"
                            disabled={!!busy}
                            onClick={() =>
                                setConfirmDisconnect(!confirmDisconnect)
                            }
                        >
                            {t('projects.sources.remove')}
                        </Button>
                        {confirmDisconnect && (
                            <div>
                                <p>
                                    {t('projects.sources.remove_description')}
                                </p>
                                <Button
                                    variant="destructive"
                                    disabled={!!busy}
                                    onClick={() =>
                                        void action('disconnect', async () => {
                                            await request(
                                                options.disconnect,
                                                'DELETE',
                                            );
                                            setConfirmDisconnect(false);
                                            router.reload();
                                        })
                                    }
                                >
                                    {t('projects.sources.confirm_remove')}
                                </Button>
                            </div>
                        )}
                    </div>
                )}
                {options.localConflict ? (
                    <p>{label('conflict')}</p>
                ) : (
                    <>
                        <p>{source ? label('update') : label('choose')}</p>
                        <p className="text-sm text-muted-foreground">
                            {t('projects.import.limits', {
                                files: l.files,
                                bytes: l.bytes,
                                file: l.fileBytes,
                                entries: l.entries,
                            })}
                        </p>
                        {saved && <p>{label('resume')}</p>}
                        <div>
                            <Button
                                type="button"
                                size="lg"
                                variant={preview ? 'outline' : 'default'}
                                className="w-full cursor-pointer border border-foreground/30 font-semibold sm:w-auto"
                                disabled={!!busy}
                                onClick={() => input.current?.click()}
                            >
                                <FolderOpen aria-hidden="true" />
                                {label('pick')}
                            </Button>
                            <input
                                ref={(el) => {
                                    input.current = el;
                                    el?.setAttribute('webkitdirectory', '');
                                }}
                                type="file"
                                multiple
                                disabled={!!busy}
                                hidden
                                onClick={(e) => {
                                    if (
                                        !(
                                            'webkitdirectory' in
                                            document.createElement('input')
                                        ) ||
                                        !globalThis.crypto?.subtle
                                    ) {
                                        e.preventDefault();
                                        setError(label('unsupported'));
                                    }
                                }}
                                onChange={(e) => {
                                    const files = Array.from(
                                        e.currentTarget.files ?? [],
                                    );
                                    e.currentTarget.value = '';
                                    void action('prepare', async () => {
                                        setPreview(null);
                                        setAck({ files: 0, bytes: 0 });
                                        const next = await prepareFolder(
                                            files,
                                            options,
                                        );

                                        if (
                                            saved &&
                                            saved.signature !== next.signature
                                        ) {
                                            throw new ImportError('mismatch');
                                        }

                                        setPreview(next);
                                    });
                                }}
                            />
                        </div>
                        {preview && (
                            <div className="space-y-2">
                                <p>
                                    {preview.folder} ·{' '}
                                    {t('projects.import.count', {
                                        files: preview.files.length,
                                        bytes: preview.bytes,
                                    })}
                                </p>
                                {preview.skipped.length > 0 && (
                                    <details>
                                        <summary>
                                            {label('skipped')} (
                                            {preview.skipped.length})
                                        </summary>
                                        <ul className="max-h-48 overflow-auto">
                                            {preview.skipped.map((s) => (
                                                <li key={s.path}>
                                                    {s.path} — {label(s.reason)}
                                                </li>
                                            ))}
                                        </ul>
                                    </details>
                                )}
                                <Button
                                    disabled={!!busy || !preview.files.length}
                                    className="cursor-pointer"
                                    onClick={() => void send(false)}
                                >
                                    <Upload aria-hidden="true" />
                                    {saved ? label('retry') : label('confirm')}
                                </Button>
                                {saved && (
                                    <Button
                                        variant="outline"
                                        disabled={!!busy}
                                        onClick={() => void send(true)}
                                    >
                                        {label('cancel')}
                                    </Button>
                                )}
                                {busy === 'transfer' && (
                                    <Button
                                        variant="outline"
                                        onClick={() => {
                                            paused.current = true;
                                        }}
                                    >
                                        {label('pause')}
                                    </Button>
                                )}
                                {saved && (
                                    <p>
                                        {label('ack')} ·{' '}
                                        {t('projects.import.count', ack)}
                                    </p>
                                )}
                            </div>
                        )}
                        {saved && !busy && (
                            <Button
                                variant="ghost"
                                onClick={() => {
                                    persist(null);
                                    setPreview(null);
                                    setNotice(label('forgot'));
                                }}
                            >
                                {label('forget')}
                            </Button>
                        )}
                    </>
                )}
                <p role="status">
                    {busy === 'prepare' ? label('prepare') : notice}
                </p>
                {error && (
                    <p role="alert" className="text-destructive">
                        {error}
                    </p>
                )}
            </CardContent>
        </Card>
    );
}
