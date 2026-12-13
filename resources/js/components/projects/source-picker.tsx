import { FolderInput, Github, HardDrive, Upload } from 'lucide-react';
import { useState } from 'react';
import FolderImportPanel from '@/components/projects/folder-import-panel';
import GitHubPicker from '@/components/projects/github-picker';
import type { GitHubOptions } from '@/components/projects/github-picker';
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
                            <GitHubPicker
                                key={
                                    github.result && 'login' in github.result
                                        ? github.result.expires_at
                                        : 'guest'
                                }
                                {...github}
                            />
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
