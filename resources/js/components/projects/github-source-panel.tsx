import { router } from '@inertiajs/react';
import { useState, useEffect, useCallback, useRef } from 'react';
import { Button } from '@/components/ui/button';
import { useTranslations } from '@/hooks/use-translations';
import { ImportError, request } from '@/lib/folder-import';
import { syncError } from '@/lib/github-selection';
import type { Repository } from '@/lib/github-selection';
import type { RepositoryScanStatus } from '@/types/local-project-source';

export type GitHubSource = Pick<Repository, 'full_name' | 'visibility'> & {
    type: 'github_repository';
    checked_at: string | null;
    sync_resume: string | null;
    branch: string;
    sha: string;
    status: RepositoryScanStatus;
    run_id: number;
    accepted: number;
    excluded: number;
};

export default function GitHubSourcePanel({
    source,
    base,
}: {
    source: GitHubSource;
    base: string;
}) {
    const { t } = useTranslations();
    const message = (key: string) => t('projects.sources.github.' + key);
    const [busy, setBusy] = useState(false);
    const [failed, setFailed] = useState(false);
    const indexing = source.status === 'pending' || source.status === 'running';
    useEffect(() => {
        if (!indexing) {
            return;
        }

        const timer = window.setTimeout(() => router.reload(), 4000);

        return () => window.clearTimeout(timer);
    }, [indexing, source]);

    const [notice, setNotice] = useState(
        source.sync_resume === 'ready' ? '' : (source.sync_resume ?? ''),
    );
    const [commits, setCommits] = useState('');
    const working = useRef(false);
    const synchronize = useCallback(
        async (authorize: boolean) => {
            if (working.current) {
                return;
            }

            working.current = true;
            setBusy(true);
            setNotice('checking');
            setCommits('');

            try {
                const result = (await request(base + '/sync', 'POST')) as {
                    status: string;
                    previous?: string;
                    sha: string;
                };
                setNotice(result.status);

                if (result.previous) {
                    setCommits(
                        result.previous.slice(0, 12) +
                            ' → ' +
                            result.sha.slice(0, 12),
                    );
                }

                router.reload();
            } catch (e) {
                const key = syncError(e instanceof ImportError ? e.code : '');

                if (key === 'expired' && authorize) {
                    setNotice('authorizing');
                    router.post(
                        base + '/sync/authorize',
                        {},
                        {
                            onFinish: () => {
                                working.current = false;
                                setBusy(false);
                            },
                        },
                    );

                    return;
                }

                setNotice(key);
            }

            working.current = false;
            setBusy(false);
        },
        [base],
    );
    const resumed = useRef(false);
    useEffect(() => {
        if (source.sync_resume === 'ready' && !resumed.current) {
            resumed.current = true;
            void synchronize(false);
        }
    }, [source.sync_resume, synchronize]);

    async function disconnect() {
        setBusy(true);
        setFailed(false);

        try {
            await request(base + '/source/' + source.run_id, 'DELETE');
            router.reload({ onFinish: () => setBusy(false) });
        } catch {
            setFailed(true);
            setBusy(false);
        }
    }

    return (
        <section className="min-w-0 space-y-2 rounded-xl border bg-card p-5 text-sm wrap-anywhere">
            <h2 className="font-semibold">
                {message('connected')} · {source.full_name} (
                {message(source.visibility)})
            </h2>
            <p>
                {message('branch')} {source.branch} · <code>{source.sha}</code>
            </p>
            <p className="text-muted-foreground">
                {message('accepted')} {source.accepted} · {message('excluded')}{' '}
                {source.excluded}
            </p>
            <p role="status">
                {message(indexing ? 'indexing' : 'index_' + source.status)}
            </p>
            {source.checked_at && (
                <p>
                    {message('checked')}{' '}
                    <time dateTime={source.checked_at}>
                        {new Date(source.checked_at).toLocaleString()}
                    </time>
                </p>
            )}
            {notice && (
                <p role="status">
                    {message(notice)} {commits}
                </p>
            )}
            <Button
                disabled={busy || indexing}
                onClick={() => void synchronize(true)}
            >
                {message('sync')}
            </Button>
            {failed && <p role="alert">{message('disconnect_error')}</p>}
            <Button
                variant="outline"
                disabled={busy}
                onClick={() => void disconnect()}
            >
                {message('disconnect')}
            </Button>
        </section>
    );
}
