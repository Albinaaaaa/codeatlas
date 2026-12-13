import { router } from '@inertiajs/react';
import { useState, useEffect } from 'react';
import { Button } from '@/components/ui/button';
import { useTranslations } from '@/hooks/use-translations';
import { request } from '@/lib/folder-import';
import type { Repository } from '@/lib/github-selection';
import type { RepositoryScanStatus } from '@/types/local-project-source';

export type GitHubSource = Pick<Repository, 'full_name' | 'visibility'> & {
    type: 'github_repository';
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
