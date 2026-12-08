import { Form, Head, Link, usePoll } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import type { ResearchProject } from '@/types/research';

type Experiment = {
    id: number;
    status: string;
    can_resume: boolean;
    repetitions: number;
    total_cases: number;
    preparation_total: number;
    preparation_completed: number;
    attempted_cases: number;
    completed_cases: number;
    failed_cases: number;
    incomplete_cases: number;
    pending_cases: number;
    skipped_cases: number;
    safe_error: string | null;
    started_at: string | null;
    heartbeat_at: string | null;
    finished_at: string | null;
    dataset_sha256: string;
    revision_fingerprints: Record<string, string>;
    dataset: { name: string; version: string; revision: string };
};
type Props = {
    project: ResearchProject;
    experiment: Experiment;
    configuration: {
        protocol: string;
        models: string[];
        methods: string[];
    } | null;
    failure_summary: {
        output_limit: number;
        connection_or_timeout: number;
        other: number;
    };
    failures: {
        id: number;
        question_id: string;
        requested_model: string;
        method: string;
        repetition_index: number;
        status: string;
    }[];
    endpoints: {
        index: string;
        start: string;
        resume: string;
        evaluation: string;
        results: string;
    };
};

export default function ExperimentShow({
    project,
    experiment,
    configuration,
    failure_summary,
    failures,
    endpoints,
}: Props) {
    const { t } = useTranslations();
    const active = ['preparing', 'queued', 'running'].includes(
        experiment.status,
    );
    const [now, setNow] = useState(Date.now);
    useEffect(() => {
        if (!active) {
            return;
        }

        const timer = window.setInterval(() => setNow(Date.now()), 1000);

        return () => window.clearInterval(timer);
    }, [active]);
    const { start, stop } = usePoll(
        2500,
        { only: ['experiment', 'failure_summary'] },
        { autoStart: false },
    );
    useEffect(() => {
        if (active) {
            start();
        } else {
            stop();
        }

        return () => stop();
    }, [active, start, stop]);
    const progress = experiment.total_cases
        ? Math.floor(
              (experiment.completed_cases / experiment.total_cases) * 100,
          )
        : 0;
    const lastActivity = experiment.heartbeat_at
        ? Date.parse(experiment.heartbeat_at)
        : NaN;
    const activityAge = Number.isFinite(lastActivity)
        ? Math.max(0, Math.floor((now - lastActivity) / 1000))
        : null;

    return (
        <>
            <Head
                title={`${t('research.experiment')} #${experiment.id} · ${project.name}`}
            />
            <main className="flex min-w-0 flex-1 flex-col gap-6 p-4 md:p-6">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-3">
                            <h1 className="text-2xl font-semibold tracking-tight break-words">
                                {t('research.experiment')} #{experiment.id}
                            </h1>
                            <Badge variant="secondary">
                                {t('research.experiment_type')}
                            </Badge>
                        </div>
                        <p className="text-sm break-words text-muted-foreground">
                            {experiment.dataset.name} ·{' '}
                            {experiment.dataset.version} ·{' '}
                            {experiment.dataset.revision}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Badge variant="outline">
                            {t('research.status_' + experiment.status)}
                        </Badge>
                        <Button variant="outline" asChild>
                            <Link href={endpoints.evaluation}>
                                {t('research.evaluation')}
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={endpoints.results}>
                                {t('research.results')}
                            </Link>
                        </Button>
                        <Button variant="outline" asChild>
                            <Link href={endpoints.index}>
                                {t('research.back')}
                            </Link>
                        </Button>
                    </div>
                </header>
                {experiment.safe_error && (
                    <Alert variant="destructive">
                        <AlertDescription>
                            {experiment.safe_error}
                        </AlertDescription>
                    </Alert>
                )}
                {failure_summary.output_limit > 0 && (
                    <Alert>
                        <AlertDescription>
                            {t('research.output_limit_help', {
                                count: failure_summary.output_limit,
                            })}
                        </AlertDescription>
                    </Alert>
                )}
                {failure_summary.connection_or_timeout > 0 && (
                    <Alert>
                        <AlertDescription>
                            {t('research.timeout_help', {
                                count: failure_summary.connection_or_timeout,
                            })}
                        </AlertDescription>
                    </Alert>
                )}
                {!active &&
                    experiment.pending_cases === 0 &&
                    experiment.completed_cases > 0 &&
                    (experiment.failed_cases > 0 ||
                        experiment.incomplete_cases > 0) && (
                        <Alert>
                            <AlertDescription className="space-y-2">
                                <p>{t('research.partial_evaluation_help')}</p>
                                <Button variant="outline" asChild>
                                    <Link href={endpoints.evaluation}>
                                        {t('research.evaluation')}
                                    </Link>
                                </Button>
                            </AlertDescription>
                        </Alert>
                    )}
                <p className="max-w-3xl text-xs text-muted-foreground">
                    {t('research.experiment_help')}
                </p>
                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('research.experiment_progress')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="min-w-0 space-y-4">
                        {active && (
                            <div className="space-y-2 rounded-lg border bg-muted/30 p-4">
                                <div
                                    role="status"
                                    className="flex items-center gap-2 text-sm font-medium"
                                >
                                    <Spinner
                                        aria-hidden="true"
                                        className="shrink-0 text-primary motion-reduce:animate-none"
                                    />
                                    <p>
                                        {t(
                                            'research.activity_' +
                                                experiment.status,
                                        )}
                                    </p>
                                </div>
                                <p className="text-sm text-muted-foreground">
                                    {t(
                                        experiment.status === 'queued'
                                            ? 'research.experiment_waiting_for_worker'
                                            : 'research.activity_' +
                                                  experiment.status +
                                                  '_help',
                                    )}
                                </p>
                                {activityAge !== null && (
                                    <p className="text-xs text-muted-foreground">
                                        {t('research.activity_updated_ago', {
                                            minutes: Math.floor(
                                                activityAge / 60,
                                            ),
                                            seconds: activityAge % 60,
                                        })}
                                    </p>
                                )}
                            </div>
                        )}
                        <div
                            role="progressbar"
                            aria-label={t('research.experiment_progress')}
                            aria-valuemin={0}
                            aria-valuemax={experiment.total_cases || 1}
                            aria-valuenow={experiment.completed_cases}
                            className="h-2 overflow-hidden rounded-full bg-muted"
                        >
                            <div
                                className="h-full bg-primary transition-all"
                                style={{ width: `${progress}%` }}
                            />
                        </div>
                        <p className="text-sm">
                            {experiment.completed_cases} /{' '}
                            {experiment.total_cases} · {progress}%
                        </p>
                        <p className="text-sm text-muted-foreground">
                            {t('research.experiment_progress_help')}
                        </p>
                        {experiment.status === 'preparing' && (
                            <p className="text-sm text-muted-foreground">
                                {t('research.preparation_progress')}:{' '}
                                {experiment.preparation_completed}/
                                {experiment.preparation_total}
                            </p>
                        )}
                        <dl className="grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                            {[
                                ['attempted_cases', experiment.attempted_cases],
                                ['completed_cases', experiment.completed_cases],
                                ['failed_cases', experiment.failed_cases],
                                [
                                    'incomplete_cases',
                                    experiment.incomplete_cases,
                                ],
                                ['pending_cases', experiment.pending_cases],
                                ['skipped_cases', experiment.skipped_cases],
                            ].map(([key, value]) => (
                                <div key={key}>
                                    <dt className="text-muted-foreground">
                                        {t('research.' + key)}
                                    </dt>
                                    <dd className="font-medium">{value}</dd>
                                </div>
                            ))}
                        </dl>
                        <p className="text-xs text-muted-foreground">
                            {t('research.last_activity')}:{' '}
                            {experiment.heartbeat_at ?? '—'}
                        </p>
                        {experiment.status === 'ready' && (
                            <Form action={endpoints.start} method="post">
                                {({ processing, errors }) => (
                                    <>
                                        <Button disabled={processing}>
                                            {t('research.start_experiment')}
                                        </Button>
                                        <InputError
                                            message={errors.experiment}
                                        />
                                    </>
                                )}
                            </Form>
                        )}
                        {experiment.can_resume && (
                            <Form action={endpoints.resume} method="post">
                                {({ processing, errors }) => (
                                    <>
                                        <Button disabled={processing}>
                                            {t('research.resume_experiment')}
                                        </Button>
                                        <InputError
                                            message={errors.experiment}
                                        />
                                    </>
                                )}
                            </Form>
                        )}
                        {experiment.can_resume &&
                            (experiment.failed_cases > 0 ||
                                experiment.incomplete_cases > 0) && (
                                <Form action={endpoints.resume} method="post">
                                    {({ processing, errors }) => (
                                        <div className="space-y-2">
                                            <input
                                                type="hidden"
                                                name="recover"
                                                value="1"
                                            />
                                            <Button disabled={processing}>
                                                {t(
                                                    'research.recover_remaining',
                                                )}
                                            </Button>
                                            <p className="max-w-3xl text-xs text-muted-foreground">
                                                {t(
                                                    'research.recover_remaining_help',
                                                )}
                                            </p>
                                            <InputError
                                                message={errors.experiment}
                                            />
                                        </div>
                                    )}
                                </Form>
                            )}
                    </CardContent>
                </Card>
                {failures.length > 0 && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t('research.failure_details')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-2">
                            {failures.map((failure) => (
                                <div
                                    key={failure.id}
                                    className="flex min-w-0 flex-wrap gap-x-3 gap-y-1 border-b pb-2 text-sm last:border-0"
                                >
                                    <span className="font-mono break-all">
                                        {failure.question_id}
                                    </span>
                                    <span className="font-mono break-all">
                                        {failure.requested_model}
                                    </span>
                                    <span className="break-words">
                                        {failure.method}
                                    </span>
                                    <span>
                                        {t('research.repetition')}{' '}
                                        {failure.repetition_index}
                                    </span>
                                    <Badge variant="outline">
                                        {t('research.status_' + failure.status)}
                                    </Badge>
                                </div>
                            ))}
                        </CardContent>
                    </Card>
                )}
                {configuration && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {t('research.experiment_configuration')}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="min-w-0 space-y-2 text-sm">
                            <p>
                                {t('research.protocol')}:{' '}
                                <span className="font-mono break-all">
                                    {configuration.protocol}
                                </span>
                            </p>
                            <p>
                                {t('research.repetitions')}:{' '}
                                {experiment.repetitions}
                            </p>
                            <p>
                                {t('research.models')}:{' '}
                                <span className="font-mono break-all">
                                    {configuration.models.join(', ')}
                                </span>
                            </p>
                            <p>
                                {t('research.methods')}:{' '}
                                <span className="font-mono break-all">
                                    {configuration.methods.join(', ')}
                                </span>
                            </p>
                            <p className="break-all">
                                SHA-256:{' '}
                                <span className="font-mono">
                                    {experiment.dataset_sha256}
                                </span>
                            </p>
                        </CardContent>
                    </Card>
                )}
            </main>
        </>
    );
}
