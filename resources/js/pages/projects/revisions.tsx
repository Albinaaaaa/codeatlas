import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { useTranslations } from '@/hooks/use-translations';
import type { IndexingStatus } from '@/lib/revisions';
import { isImportedCommit, revisionStatus, shortSha } from '@/lib/revisions';

type Attempt = {
    id: number;
    status: IndexingStatus;
    started_at: string | null;
    completed_at: string | null;
    duration_seconds: number | null;
};

type AttemptDetails = Attempt & {
    stages: { name: string; status: IndexingStatus }[];
};
type Page<T> = {
    data: T[];
    prev_page_url: string | null;
    next_page_url: string | null;
    current_page: number;
};
type Revision = {
    id: number;
    identifier: string;
    created_at: string | null;
    source_type: string;
    source_name: string | null;
    active: boolean;
    source_connected: boolean;
    file_count: number | null;
    latest_attempt: Attempt | null;
    last_success: Attempt | null;
    statistics: Record<string, number>;
    commits: {
        repository: string;
        branch: string;
        sha: string;
        associated_at: string | null;
    }[];
    current_sha: string | null;
    current_branch: string | null;
    analysis_url: string;
    attempts_url: string;
};

function useRevisionLabels() {
    const { t, locale } = useTranslations();
    const formatter = new Intl.DateTimeFormat(locale, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });

    return {
        label: (key: string) => t('projects.revisions.' + key),
        time: (value: string | null) =>
            value ? formatter.format(new Date(value)) : '—',
        status: (value: string) =>
            value === 'pending'
                ? t('projects.revisions.queued')
                : value === 'not_started'
                  ? t('projects.analysis.not_started')
                  : t('projects.scan.status.' + value),
    };
}

function AttemptHistory({ url }: { url: string }) {
    const { label, time, status } = useRevisionLabels();
    const [data, setData] = useState<Page<AttemptDetails> | null>(null);
    const [busy, setBusy] = useState(false);
    const [failedUrl, setFailedUrl] = useState<string | null>(null);

    async function load(page: string) {
        setBusy(true);
        setFailedUrl(null);

        try {
            const result = await fetch(page, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });

            if (!result.ok || result.redirected) {
                throw new Error();
            }

            setData((await result.json()) as Page<AttemptDetails>);
        } catch {
            setFailedUrl(page);
        } finally {
            setBusy(false);
        }
    }

    return (
        <details
            className="rounded-md border p-3"
            onToggle={(event) => {
                if (event.currentTarget.open && !data && !busy && !failedUrl) {
                    void load(url);
                }
            }}
        >
            <summary className="cursor-pointer font-medium">
                {label('attempts')}
            </summary>
            {busy && (
                <p role="status" className="mt-2 text-muted-foreground">
                    {label('loading')}
                </p>
            )}
            {failedUrl && (
                <div className="mt-2 space-y-2">
                    <p role="alert">{label('load_error')}</p>
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => void load(failedUrl)}
                    >
                        {label('retry')}
                    </Button>
                </div>
            )}
            {data && data.data.length === 0 && (
                <p className="mt-2">{label('no_attempts')}</p>
            )}
            {data && (
                <>
                    <ol className="mt-2 space-y-2">
                        {data.data.map((attempt) => (
                            <li
                                key={attempt.id}
                                className="space-y-1 rounded-md bg-muted/40 p-2"
                            >
                                <p className="font-medium">
                                    #{attempt.id} · {status(attempt.status)}
                                </p>
                                <p>
                                    {label('started')}{' '}
                                    {time(attempt.started_at)} ·{' '}
                                    {label('finished')}{' '}
                                    {time(attempt.completed_at)}
                                    {attempt.duration_seconds !== null &&
                                        ' · ' +
                                            attempt.duration_seconds +
                                            ' ' +
                                            label('seconds')}
                                </p>
                                {attempt.status === 'failed' && (
                                    <p>{label('attempt_failed')}</p>
                                )}
                                {attempt.stages.length > 0 && (
                                    <ul className="flex flex-wrap gap-2">
                                        {attempt.stages.map((stage) => (
                                            <li key={stage.name}>
                                                <Badge variant="outline">
                                                    {label(
                                                        'stage.' + stage.name,
                                                    )}{' '}
                                                    · {status(stage.status)}
                                                </Badge>
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </li>
                        ))}
                    </ol>
                    <div className="mt-2 flex flex-wrap gap-2">
                        {data.prev_page_url && (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={busy}
                                onClick={() => void load(data.prev_page_url!)}
                            >
                                {label('previous')}
                            </Button>
                        )}
                        {data.next_page_url && (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={busy}
                                onClick={() => void load(data.next_page_url!)}
                            >
                                {label('next')}
                            </Button>
                        )}
                    </div>
                </>
            )}
        </details>
    );
}

export default function Revisions({
    project,
    revisions,
}: {
    project: { id: number; name: string };
    revisions: Page<Revision>;
}) {
    const { label, time, status } = useRevisionLabels();
    const [loading, setLoading] = useState(false);
    const [loadFailed, setLoadFailed] = useState(false);

    function pageFailed() {
        setLoadFailed(true);

        return false;
    }

    return (
        <main className="min-w-0 space-y-5 p-4 md:p-6">
            <Head title={label('title') + ' · ' + project.name} />
            <header className="flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h1 className="text-2xl font-semibold">{label('title')}</h1>
                    <p className="text-sm text-muted-foreground">
                        {project.name}
                    </p>
                </div>
                <Button variant="outline" asChild>
                    <Link href={'/projects/' + project.id}>
                        {label('return_current')}
                    </Link>
                </Button>
            </header>
            {loading && <p role="status">{label('loading')}</p>}
            {loadFailed && <p role="alert">{label('page_error')}</p>}
            {revisions.data.length === 0 && <p>{label('empty')}</p>}
            {revisions.data.map((revision) => (
                <Card key={revision.id}>
                    <CardContent className="min-w-0 space-y-3 py-4 text-sm">
                        <div className="flex flex-wrap items-start justify-between gap-3">
                            <div className="min-w-0 space-y-1">
                                <div className="flex flex-wrap gap-2">
                                    <Badge variant="outline">
                                        {label(revision.source_type)}
                                    </Badge>
                                    {revision.active && (
                                        <Badge>{label('active')}</Badge>
                                    )}
                                    {!revision.source_connected && (
                                        <Badge variant="secondary">
                                            {label('disconnected')}
                                        </Badge>
                                    )}
                                    <Badge variant="secondary">
                                        {status(
                                            revisionStatus(
                                                revision.latest_attempt
                                                    ?.status ?? null,
                                                !!revision.last_success,
                                            ),
                                        )}
                                    </Badge>
                                </div>
                                {revision.source_name && (
                                    <h2 className="font-medium break-all">
                                        {revision.source_name}
                                    </h2>
                                )}
                                <p className="font-mono text-xs break-all">
                                    #{revision.id} · {revision.identifier}
                                </p>
                                <p className="text-muted-foreground">
                                    {label('created')}{' '}
                                    {time(revision.created_at)}
                                </p>
                            </div>
                            <Button size="sm" variant="outline" asChild>
                                <Link href={revision.analysis_url}>
                                    {label('view_analysis')}
                                </Link>
                            </Button>
                        </div>
                        <div className="flex flex-wrap gap-x-4 gap-y-1">
                            {revision.file_count !== null && (
                                <p>
                                    {label('files')} {revision.file_count}
                                </p>
                            )}
                            {Object.entries(revision.statistics).map(
                                ([key, count]) => (
                                    <p key={key}>
                                        {label(key)} {count}
                                    </p>
                                ),
                            )}
                        </div>
                        {revision.latest_attempt && (
                            <p>
                                {label('latest_attempt')} #
                                {revision.latest_attempt.id} ·{' '}
                                {status(revision.latest_attempt.status)}
                            </p>
                        )}
                        {revision.last_success && (
                            <p>
                                {label('last_success')}{' '}
                                {time(revision.last_success.completed_at)}
                            </p>
                        )}
                        {revision.current_sha && (
                            <details>
                                <summary className="cursor-pointer break-all">
                                    {label('imported_commit')}{' '}
                                    {revision.current_branch} ·{' '}
                                    <code>
                                        {shortSha(revision.current_sha)}
                                    </code>
                                </summary>
                                <code className="break-all">
                                    {revision.current_sha}
                                </code>
                            </details>
                        )}
                        {revision.commits.length > 0 && (
                            <details className="rounded-md border p-3">
                                <summary className="cursor-pointer font-medium">
                                    {label('commits')} (
                                    {revision.commits.length})
                                </summary>
                                <ul className="mt-2 space-y-2">
                                    {revision.commits.map((commit) => (
                                        <li
                                            key={
                                                commit.sha + '/' + commit.branch
                                            }
                                        >
                                            <details>
                                                <summary className="cursor-pointer break-all">
                                                    {commit.repository} ·{' '}
                                                    {commit.branch} ·{' '}
                                                    <code>
                                                        {shortSha(commit.sha)}
                                                    </code>
                                                    {isImportedCommit(
                                                        commit,
                                                        revision.current_sha,
                                                        revision.current_branch,
                                                    ) &&
                                                        ' · ' +
                                                            label(
                                                                'imported_commit',
                                                            )}
                                                </summary>
                                                <p className="break-all">
                                                    <code>{commit.sha}</code> ·{' '}
                                                    {label('associated')}{' '}
                                                    {time(commit.associated_at)}
                                                </p>
                                            </details>
                                        </li>
                                    ))}
                                </ul>
                            </details>
                        )}
                        <AttemptHistory url={revision.attempts_url} />
                    </CardContent>
                </Card>
            ))}
            <nav
                aria-label={label('pagination')}
                className="flex flex-wrap items-center gap-2"
            >
                {[
                    ['previous', revisions.prev_page_url],
                    ['next', revisions.next_page_url],
                ].map(
                    ([key, url]) =>
                        url && (
                            <Button key={key} variant="outline" asChild>
                                <Link
                                    href={url}
                                    onStart={() => {
                                        setLoadFailed(false);
                                        setLoading(true);
                                    }}
                                    onNetworkError={pageFailed}
                                    onHttpException={pageFailed}
                                    onFinish={() => setLoading(false)}
                                >
                                    {label(key!)}
                                </Link>
                            </Button>
                        ),
                )}
            </nav>
        </main>
    );
}
