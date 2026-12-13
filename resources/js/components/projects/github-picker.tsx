import { router } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import { ImportError, request } from '@/lib/folder-import';
import {
    importErrorKey,
    defaultBranch,
    searchRepositories,
} from '@/lib/github-selection';
import type { Repository } from '@/lib/github-selection';

type Selection = Pick<Repository, 'full_name' | 'visibility'> & {
    branch: string;
    sha: string;
    selection_id: string;
};

type Account = {
    login: string;
    expires_at: number;
    installations: {
        id: number;
        login: string;
        type: 'User' | 'Organization';
    }[];
    selection?: Selection;
};

export type GitHubOptions = {
    start: string | null;
    install: string | null;
    base: string;
    open: boolean;
    result: null | { error: 'denied' | 'limited' | 'failed' } | Account;
};

type Branches = { repository: Repository; branches: string[] };

const selectStyle =
    'h-10 w-full min-w-0 rounded-md border border-input bg-background px-3 text-sm text-foreground focus-visible:ring-2 focus-visible:ring-ring';

function errorKey(error: unknown) {
    if (error instanceof ImportError) {
        switch (error.code) {
            case '401':
            case '410':
            case '419':
                return 'expired';
            case '403':
            case '429':
                return 'limited';
            case '404':
            case '422':
                return 'missing';
            case '409':
                return 'conflict';
            case '413':
                return 'limit';
        }
    }

    return 'api_error';
}

export default function GitHubPicker({
    start,
    install,
    base,
    result,
}: GitHubOptions) {
    const { t } = useTranslations();
    const message = (key: string) => t(`projects.sources.github.${key}`);
    const account = result && 'login' in result ? result : null;
    const [installation, setInstallation] = useState(
        account?.installations.length === 1 ? account.installations[0].id : 0,
    );
    const [repositories, setRepositories] = useState<Repository[] | null>(null);
    const [query, setQuery] = useState('');
    const [activeIndex, setActiveIndex] = useState(0);
    const [repository, setRepository] = useState(0);
    const [data, setData] = useState<Branches | null>(null);
    const [branch, setBranch] = useState('');
    const [error, setError] = useState('');
    const [busy, setBusy] = useState('');
    const [attempt, setAttempt] = useState(0);
    const expired = error === 'expired';
    const selection = account?.selection;
    const hasAccount = account && !expired;
    const selected =
        data?.repository ??
        repositories?.find((item) => item.id === repository);
    const matching = searchRepositories(repositories ?? [], query);

    const loadBranches = useCallback(
        async (id: number) => {
            setRepository(id);

            setBusy('loading_branches');

            try {
                const response = (await request(
                    base + '/branches',
                    'POST',
                    JSON.stringify({
                        installation_id: installation,
                        repository_id: id,
                    }),
                )) as Branches;
                setData(response);
                setBranch(
                    defaultBranch(
                        response.branches,
                        response.repository.default_branch,
                    ),
                );
            } catch (e) {
                setError(errorKey(e));
            } finally {
                setBusy('');
            }
        },
        [base, installation],
    );

    useEffect(() => {
        if (!account) {
            return;
        }

        const timer = window.setTimeout(
            () => setError('expired'),
            account.expires_at * 1000 - Date.now(),
        );

        return () => window.clearTimeout(timer);
    }, [account]);

    useEffect(() => {
        if (!installation || expired || selection) {
            return;
        }

        let active = true;
        const timer = window.setTimeout(async () => {
            try {
                const response = (await request(
                    base + '/repositories',
                    'POST',
                    JSON.stringify({ installation_id: installation }),
                )) as { repositories: Repository[] };

                if (active) {
                    setRepositories(response.repositories);

                    if (response.repositories.length === 1) {
                        void loadBranches(response.repositories[0].id);
                    }
                }
            } catch (e) {
                if (active) {
                    setError(errorKey(e));
                }
            }
        }, 0);

        return () => {
            active = false;
            window.clearTimeout(timer);
        };
    }, [base, installation, selection, expired, attempt, loadBranches]);

    function resetRepository() {
        setQuery('');
        setActiveIndex(0);
        setRepository(0);
        setData(null);
        setBranch('');
    }

    function reloadRepositories(id: number) {
        setError('');
        setInstallation(id);
        setRepositories(null);
        resetRepository();
        setAttempt((value) => value + 1);
    }

    async function finish(cancel: boolean) {
        setBusy(cancel ? 'cancelling' : 'resolving');

        try {
            if (cancel) {
                await request(base + '/selection', 'DELETE');
            } else {
                await request(
                    base + '/confirm',
                    'POST',
                    JSON.stringify({
                        installation_id: installation,
                        repository_id: repository,
                        branch,
                    }),
                );
            }

            router.reload({ only: ['github'], onFinish: () => setBusy('') });
        } catch (e) {
            setError(errorKey(e));
            setBusy('');
        }
    }

    async function importSelection(id: string) {
        if (busy) {
            return;
        }

        setError('');
        setBusy('importing');

        try {
            await request(
                base + '/import',
                'POST',
                JSON.stringify({ selection_id: id }),
            );
            router.reload({ onFinish: () => setBusy('') });
        } catch (e) {
            setError(
                (e instanceof ImportError ? importErrorKey(e.code) : null) ??
                    errorKey(e),
            );
            setBusy('');
        }
    }

    function repositoryFields() {
        if (!installation) {
            return null;
        }

        if (error) {
            return (
                <Button
                    variant="outline"
                    onClick={() => reloadRepositories(installation)}
                >
                    {message('retry')}
                </Button>
            );
        }

        if (repositories === null) {
            return <p role="status">{message('loading_repos')}</p>;
        }

        if (!repositories.length) {
            return <p role="status">{message('no_repos')}</p>;
        }

        return (
            <>
                {selected ? (
                    <div className="space-y-2">
                        <p className="font-medium">{message('repository')}</p>
                        <div className="flex flex-wrap items-center gap-2 rounded-md border bg-muted/30 px-3 py-2">
                            <strong className="min-w-0 flex-1 wrap-anywhere">
                                {selected.full_name}
                            </strong>
                            <span className="text-xs text-muted-foreground">
                                {message(selected.visibility)}
                            </span>
                            {repositories.length > 1 && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => {
                                        resetRepository();
                                        requestAnimationFrame(() =>
                                            document
                                                .getElementById('github-query')
                                                ?.focus(),
                                        );
                                    }}
                                >
                                    {message('change_repo')}
                                </Button>
                            )}
                        </div>
                    </div>
                ) : (
                    <div className="space-y-2">
                        <Label htmlFor="github-query">
                            {message('repository')}
                        </Label>
                        <div className="overflow-hidden rounded-md border border-input focus-within:border-ring">
                            <Input
                                id="github-query"
                                role="combobox"
                                autoComplete="off"
                                aria-autocomplete="list"
                                aria-controls="github-results"
                                aria-expanded={true}
                                aria-activedescendant={
                                    matching.length
                                        ? 'github-match-' + activeIndex
                                        : undefined
                                }
                                placeholder={message('search')}
                                className="rounded-none border-0 shadow-none"
                                value={query}
                                onChange={(e) => {
                                    setQuery(e.target.value);
                                    setActiveIndex(0);
                                }}
                                onKeyDown={(e) => {
                                    if (
                                        !matching.length ||
                                        e.nativeEvent.isComposing
                                    ) {
                                        return;
                                    }

                                    if (e.key === 'Enter') {
                                        e.preventDefault();
                                        void loadBranches(
                                            matching[activeIndex].id,
                                        );
                                    }

                                    if (
                                        e.key === 'ArrowDown' ||
                                        e.key === 'ArrowUp'
                                    ) {
                                        e.preventDefault();
                                        const index = Math.max(
                                            0,
                                            Math.min(
                                                matching.length - 1,
                                                activeIndex +
                                                    (e.key === 'ArrowDown'
                                                        ? 1
                                                        : -1),
                                            ),
                                        );
                                        setActiveIndex(index);
                                        document
                                            .getElementById(
                                                'github-match-' + index,
                                            )
                                            ?.scrollIntoView({
                                                block: 'nearest',
                                            });
                                    }
                                }}
                            />
                            <div
                                id="github-results"
                                role="listbox"
                                aria-label={message('repository')}
                                className="max-h-44 overflow-y-auto border-t"
                            >
                                {matching.map((item, index) => (
                                    <button
                                        type="button"
                                        key={item.id}
                                        role="option"
                                        id={'github-match-' + index}
                                        tabIndex={-1}
                                        aria-selected={activeIndex === index}
                                        className="flex w-full cursor-pointer items-center justify-between gap-2 px-3 py-2 text-left hover:bg-accent aria-selected:bg-primary/10"
                                        onClick={() =>
                                            void loadBranches(item.id)
                                        }
                                    >
                                        <span className="min-w-0 wrap-anywhere">
                                            {item.full_name}
                                        </span>
                                        <span className="text-xs text-muted-foreground">
                                            {message(item.visibility)}
                                        </span>
                                    </button>
                                ))}
                            </div>
                            {!matching.length && (
                                <p
                                    className="p-3 text-muted-foreground"
                                    role="status"
                                >
                                    {message('no_matches')}
                                </p>
                            )}
                        </div>
                    </div>
                )}
                {data && !data.branches.length && (
                    <p role="status">{message('no_branches')}</p>
                )}
                {data && data.branches.length > 0 && (
                    <>
                        <Label htmlFor="github-branch">
                            {message('branch')}
                        </Label>
                        <select
                            id="github-branch"
                            className={selectStyle}
                            value={branch}
                            onChange={(e) => setBranch(e.target.value)}
                        >
                            <option value="" disabled>
                                {message('choose_branch')}
                            </option>
                            {data.branches.map((name) => (
                                <option key={name} value={name}>
                                    {name}
                                    {name === data.repository.default_branch
                                        ? ' · ' + message('default')
                                        : ''}
                                </option>
                            ))}
                        </select>
                        <Button
                            disabled={!branch}
                            onClick={() => void finish(false)}
                        >
                            {message('confirm')}
                        </Button>
                    </>
                )}
            </>
        );
    }

    function accountFields(user: Account) {
        if (selection) {
            return (
                <section
                    role="status"
                    className="space-y-1 rounded-md border bg-muted/40 p-3 wrap-anywhere"
                >
                    <strong>{message('confirmed')}</strong>
                    <p>
                        {selection.full_name} · {message(selection.visibility)}
                    </p>
                    <p>
                        {selection.branch} ·{' '}
                        <code title={selection.sha}>
                            {selection.sha.slice(0, 12)}
                        </code>
                    </p>
                    <Button
                        type="button"
                        disabled={!!busy}
                        onClick={() =>
                            void importSelection(selection.selection_id)
                        }
                    >
                        {message('import')}
                    </Button>
                </section>
            );
        }

        if (!user.installations.length) {
            return (
                <>
                    <p>{message('empty')}</p>
                    {install && (
                        <Button asChild variant="outline">
                            <a
                                href={install}
                                target="_blank"
                                rel="noopener noreferrer"
                            >
                                {message('install')}
                            </a>
                        </Button>
                    )}
                </>
            );
        }

        return (
            <fieldset disabled={!!busy} className="min-w-0 space-y-3">
                <Label htmlFor="github-installation">
                    {message('verified')}
                </Label>
                <select
                    id="github-installation"
                    className={selectStyle}
                    value={installation}
                    onChange={(e) => reloadRepositories(Number(e.target.value))}
                >
                    <option value={0} disabled>
                        {message('choose_account')}
                    </option>
                    {user.installations.map((item) => (
                        <option key={item.id} value={item.id}>
                            {item.login} ({message(item.type)})
                        </option>
                    ))}
                </select>
                {repositoryFields()}
            </fieldset>
        );
    }

    return (
        <div className="min-w-0 space-y-3 text-sm">
            {result && 'error' in result && (
                <p role="alert">{message(result.error)}</p>
            )}
            {error && <p role="alert">{message(error)}</p>}
            {hasAccount && (
                <>
                    <p>
                        {message('account')} <strong>@{account.login}</strong>
                    </p>
                    {accountFields(account)}
                </>
            )}
            {busy && (
                <p role="status" className="flex items-center gap-2">
                    <Spinner />
                    {message(busy)}
                </p>
            )}
            <p className="text-muted-foreground">{message('snapshot')}</p>
            <div className="flex flex-wrap gap-2">
                {start && (
                    <Button
                        disabled={!!busy}
                        variant={
                            hasAccount && account.installations.length
                                ? 'outline'
                                : 'default'
                        }
                        onClick={() => {
                            setBusy('authorizing');
                            router.post(
                                start,
                                {},
                                { onFinish: () => setBusy('') },
                            );
                        }}
                    >
                        {message(result ? 'restart' : 'authorize')}
                    </Button>
                )}
                {hasAccount && (
                    <Button
                        disabled={!!busy}
                        variant="outline"
                        onClick={() => void finish(true)}
                    >
                        {message('cancel')}
                    </Button>
                )}
            </div>
        </div>
    );
}
