import { router } from '@inertiajs/react';
import { FolderInput, Github, HardDrive, Upload } from 'lucide-react';
import { useState } from 'react';
import FolderImportPanel from '@/components/projects/folder-import-panel';
import { LocalDirectoryForm } from '@/components/projects/local-source-panel';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { useTranslations } from '@/hooks/use-translations';
import type { Options } from '@/lib/folder-import';
import type { ProjectSourceEndpoints } from '@/types/local-project-source';

const choiceStyle =
    'flex cursor-pointer items-start gap-3 rounded-lg border-2 border-foreground/30 bg-muted/30 p-4 shadow-sm transition-colors hover:border-foreground/50 hover:bg-accent has-checked:border-primary has-checked:bg-primary/10 has-focus-visible:ring-2 has-focus-visible:ring-ring has-focus-visible:ring-offset-2 has-focus-visible:ring-offset-background has-disabled:cursor-not-allowed has-disabled:opacity-50';

export type GitHubOptions = {
    start: string | null;
    install: string | null;
    open: boolean;
    result:
        | null
        | { error: 'denied' | 'limited' | 'failed' }
        | {
              login: string;
              installations: {
                  id: number;
                  login: string;
                  type: 'User' | 'Organization';
              }[];
          };
};

function GitHubPanel({ start, install, result }: GitHubOptions) {
    const { t } = useTranslations();
    const message = (key: string) => t(`projects.sources.github.${key}`);
    const account = result && 'login' in result ? result : null;

    return (
        <div className="space-y-3 text-sm">
            {result && 'error' in result && (
                <p role="alert">{message(result.error)}</p>
            )}
            {account && (
                <>
                    <p>
                        {message('account')} <strong>@{account.login}</strong>
                    </p>
                    {account.installations.length ? (
                        <>
                            <p>{message('verified')}</p>
                            <ul className="list-disc pl-5">
                                {account.installations.map((item) => (
                                    <li key={item.id}>
                                        {item.login} ({message(item.type)})
                                    </li>
                                ))}
                            </ul>
                        </>
                    ) : (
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
                    )}
                </>
            )}
            <p className="text-muted-foreground">{message('next')}</p>
            {start && (
                <Button onClick={() => router.post(start)}>
                    {message(result ? 'restart' : 'authorize')}
                </Button>
            )}
        </div>
    );
}

export default function SourcePicker({
    github,
    projectId,
    options,
    endpoints,
    configured,
}: {
    projectId: number;
    github: GitHubOptions;
    options: Options;
    endpoints: ProjectSourceEndpoints | null;
    configured: boolean;
}) {
    const { t } = useTranslations();
    const [open, setOpen] = useState(github.open);
    const [method, setMethod] = useState(github.open ? 'github' : 'computer');
    const [busy, setBusy] = useState(false);

    return (
        <Card>
            <CardContent className="space-y-3 pt-6">
                <p>{t('projects.sources.picker_help')}</p>
                <Dialog
                    open={open}
                    onOpenChange={(next) => {
                        if (!busy) {
                            setOpen(next);
                        }
                    }}
                >
                    <DialogTrigger asChild>
                        <Button size="lg" className="cursor-pointer">
                            <FolderInput aria-hidden="true" />
                            {t('projects.sources.connect')}
                        </Button>
                    </DialogTrigger>
                    <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                        <DialogHeader>
                            <DialogTitle>
                                {t('projects.sources.connect')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('projects.sources.picker_help')}
                            </DialogDescription>
                        </DialogHeader>
                        <fieldset disabled={busy} className="space-y-3">
                            <legend className="sr-only">
                                {t('projects.sources.type_label')}
                            </legend>
                            <label className={choiceStyle}>
                                <Upload
                                    aria-hidden="true"
                                    className="mt-0.5 size-5 shrink-0"
                                />
                                <input
                                    type="radio"
                                    className="order-last mt-1 ml-auto size-4 shrink-0 accent-primary"
                                    name="source-method"
                                    value="computer"
                                    checked={method === 'computer'}
                                    onChange={() => setMethod('computer')}
                                />
                                <span className="text-sm text-muted-foreground">
                                    <strong className="mb-1 block text-base text-foreground">
                                        {t('projects.sources.computer')}
                                    </strong>
                                    {t('projects.sources.computer_help')}
                                </span>
                            </label>
                            {endpoints && (
                                <label className={choiceStyle}>
                                    <HardDrive
                                        aria-hidden="true"
                                        className="mt-0.5 size-5 shrink-0"
                                    />
                                    <input
                                        type="radio"
                                        className="order-last mt-1 ml-auto size-4 shrink-0 accent-primary"
                                        name="source-method"
                                        value="server"
                                        checked={method === 'server'}
                                        disabled={!configured}
                                        onChange={() => setMethod('server')}
                                    />
                                    <span className="text-sm text-muted-foreground">
                                        <strong className="mb-1 block text-base text-foreground">
                                            {t('projects.sources.server')}
                                        </strong>
                                        {t(
                                            configured
                                                ? 'projects.sources.server_help'
                                                : 'projects.sources.configuration.description',
                                        )}
                                    </span>
                                </label>
                            )}
                            <label className={choiceStyle}>
                                <Github
                                    aria-hidden="true"
                                    className="mt-0.5 size-5 shrink-0"
                                />
                                <input
                                    type="radio"
                                    className="order-last mt-1 ml-auto size-4 shrink-0 accent-primary"
                                    name="source-method"
                                    value="github"
                                    checked={method === 'github'}
                                    disabled={!github.start}
                                    onChange={() => setMethod('github')}
                                />
                                <span className="text-sm text-muted-foreground">
                                    <strong className="mb-1 block text-base text-foreground">
                                        {t('projects.sources.github.title')}
                                    </strong>
                                    {t(
                                        github.start
                                            ? 'projects.sources.github.help'
                                            : options.localConflict
                                              ? 'projects.sources.github.conflict'
                                              : 'projects.sources.github.unavailable',
                                    )}
                                </span>
                            </label>
                        </fieldset>
                        {method === 'github' && github.start && (
                            <GitHubPanel {...github} />
                        )}
                        <div hidden={method !== 'computer'}>
                            <FolderImportPanel
                                projectId={projectId}
                                options={options}
                                source={null}
                                onBusyChange={setBusy}
                            />
                        </div>
                        {method === 'server' && endpoints && (
                            <LocalDirectoryForm
                                embedded
                                endpoints={endpoints}
                                onSuccess={() => setOpen(false)}
                            />
                        )}
                    </DialogContent>
                </Dialog>
            </CardContent>
        </Card>
    );
}
