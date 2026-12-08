import { Form, Head, Link, useForm, usePoll } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import type { ResearchProject } from '@/types/research';

type Configuration = {
    provider: string;
    model: string;
    url: string;
    external: boolean;
    related_family: boolean;
    timeout: number;
    max_output_tokens: number;
    concurrency: number;
    requests_per_minute: number;
    max_attempts: number;
    prompt_version: string;
    rubric_version: string;
    confirmation_hash: string;
};
type Agreement = {
    n: number;
    exact_agreement: number | null;
    disagreements: number;
    mean_absolute_error: number | null;
    quadratic_weighted_kappa: number | null;
    fact_agreement: number | null;
};
type Run = Omit<
    Configuration,
    'related_family' | 'external' | 'confirmation_hash'
> & {
    id: number;
    status: string;
    scope: string;
    provider_identity: Record<string, string> | null;
    in_flight: number;
    stale_running: number;
    counts: {
        total: number;
        pending: number;
        running: number;
        completed: number;
        failed: number;
    };
    case_counts: {
        successful: number;
        incomplete: number;
        failed: number;
        missing: number;
    };
    sample: {
        size: number;
        seed: number;
        coverage: Record<string, { covered: number; available: number }>;
    } | null;
};
type JudgeResult = {
    score: number;
    explanation: string;
    required_facts_satisfied: number[];
    required_facts_missing: number[];
    incorrect_or_unsupported_claims: string[];
    uncertainty: string;
    needs_human_review: boolean;
};
type EvaluationItem = {
    id: number;
    case_identifier: string;
    status: string;
    score: number | null;
    needs_human_review: boolean;
    automatic_review_flag: boolean;
    inference_recovery: boolean;
    sampled: boolean;
    safe_error: string | null;
    judge_attempts: number;
    evaluated_at: string | null;
    prompt_hash: string | null;
    input: {
        question?: string;
        reference_answer?: string;
        generated_answer?: string;
        required_facts?: string[];
        ground_truth_evidence?: {
            path: string;
            start_line: number;
            end_line: number;
            lines: string[];
        }[];
    };
    result: JudgeResult | null;
    human: { source: string; score: number | null; reviewer: string } | null;
    latest_review: {
        decision: string;
        score: number | null;
        reviewer_id: number;
        payload: { notes: string; fact_coverage: boolean[] };
    } | null;
};
type Evaluation = {
    run: Run;
    summary: {
        ai_only: {
            score_counts: number[];
            original_protocol_score_counts: number[];
            recovered_score_counts: number[];
        };
        human_verified: { score_counts: number[] };
        needs_human_review: number;
        uncertain_reviews: number;
        agreement_all_reviewed: Agreement;
        agreement_validation_sample: Agreement;
        usage: {
            input_tokens: number;
            output_tokens: number;
            estimated_cost_usd: number | null;
            unknown_usage_calls: number;
            unpriced_calls: number;
        };
    };
    items: EvaluationItem[];
    pagination: { page: number; pages: number; total: number; filter: string };
};
type Props = {
    project: ResearchProject;
    experiment: { id: number; status: string };
    configuration: Configuration | null;
    configuration_error: string | null;
    runs: { id: number; scope: string; status: string; model: string }[];
    evaluation: Evaluation | null;
    endpoints: {
        index: string;
        start: string;
        human: string;
        pause: string | null;
        resume: string | null;
        sample: string | null;
        export: string | null;
        review: string | null;
    };
};

const inputClass =
    'rounded-md border border-input bg-background px-3 py-2 text-sm';
const percent = (value: number | null) =>
    value === null ? '—' : `${(value * 100).toFixed(1)}%`;

export default function AiEvaluate(props: Props & { assisted?: Assisted }) {
    return props.assisted ? (
        <AssistedEvaluation
            project={props.project}
            experiment={props.experiment}
            assisted={props.assisted}
        />
    ) : (
        <AutomaticAiEvaluate {...props} />
    );
}

function AutomaticAiEvaluate({
    project,
    experiment,
    configuration,
    configuration_error,
    runs,
    evaluation,
    endpoints,
}: Props) {
    const { t } = useTranslations();
    const [consent, setConsent] = useState(false);
    const active =
        evaluation !== null &&
        (evaluation.run.status === 'running' ||
            evaluation.run.counts.running > 0);
    const { start, stop } = usePoll(
        5000,
        { only: ['evaluation', 'runs'] },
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
    const settled = [
        'completed',
        'partially_completed',
        'failed',
        'interrupted',
    ].includes(experiment.status);
    const run = evaluation?.run;
    const progress =
        run && run.counts.total
            ? Math.floor(
                  ((run.counts.completed + run.counts.failed) /
                      run.counts.total) *
                      100,
              )
            : 0;
    const link = (filter: string, page = 1) =>
        `${endpoints.index}?mode=automatic&run=${run?.id}&filter=${filter}&page=${page}`;

    return (
        <>
            <Head title={`${t('research.ai_evaluation')} · ${project.name}`} />
            <main className="flex min-w-0 flex-1 flex-col gap-6 p-4 md:p-6">
                <header className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <h1 className="text-2xl font-semibold">
                            {t('research.ai_evaluation')}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            {t('research.experiment')} #{experiment.id}
                        </p>
                    </div>
                    <Button variant="outline" asChild>
                        <Link href={endpoints.human}>
                            {t('research.evaluation')}
                        </Link>
                    </Button>
                </header>
                <Alert>
                    <AlertDescription>
                        {t('research.ai_separate_help')}
                    </AlertDescription>
                </Alert>
                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('research.ai_judge_configuration')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        {configuration_error && (
                            <p className="text-sm text-muted-foreground">
                                {configuration_error}
                            </p>
                        )}
                        {configuration && (
                            <>
                                <p className="text-sm break-all">
                                    {configuration.provider} ·{' '}
                                    {configuration.model} · {configuration.url}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {t('research.ai_limits', {
                                        tokens: configuration.max_output_tokens,
                                        timeout: configuration.timeout,
                                        concurrency: configuration.concurrency,
                                        rpm: configuration.requests_per_minute,
                                    })}
                                </p>
                                {configuration.related_family && (
                                    <Alert>
                                        <AlertDescription>
                                            {t('research.ai_family_warning')}
                                        </AlertDescription>
                                    </Alert>
                                )}
                                <Form action={endpoints.start} method="post">
                                    {({ processing, errors }) => (
                                        <div className="flex flex-col items-start gap-3">
                                            <input
                                                type="hidden"
                                                name="configuration_hash"
                                                value={
                                                    configuration.confirmation_hash
                                                }
                                            />
                                            <label className="space-y-1 text-sm">
                                                <span className="block">
                                                    {t('research.ai_scope')}
                                                </span>
                                                <select
                                                    name="scope"
                                                    className={inputClass}
                                                    defaultValue="primary"
                                                >
                                                    <option value="primary">
                                                        {t(
                                                            'research.ai_primary',
                                                        )}
                                                    </option>
                                                    <option value="diagnostic">
                                                        {t(
                                                            'research.ai_diagnostic',
                                                        )}
                                                    </option>
                                                </select>
                                            </label>
                                            {configuration.external && (
                                                <label className="flex max-w-3xl items-start gap-2 text-sm">
                                                    <input
                                                        type="checkbox"
                                                        name="external_opt_in"
                                                        value="1"
                                                        checked={consent}
                                                        onChange={(e) =>
                                                            setConsent(
                                                                e.target
                                                                    .checked,
                                                            )
                                                        }
                                                        className="mt-1"
                                                    />
                                                    {t(
                                                        'research.ai_external_consent',
                                                        {
                                                            destination:
                                                                configuration.url,
                                                        },
                                                    )}
                                                </label>
                                            )}
                                            <Button
                                                disabled={
                                                    processing ||
                                                    !settled ||
                                                    (configuration.external &&
                                                        !consent)
                                                }
                                            >
                                                {t('research.ai_start')}
                                            </Button>
                                            {!settled && (
                                                <p className="text-sm text-muted-foreground">
                                                    {t(
                                                        'research.ai_wait_for_experiment',
                                                    )}
                                                </p>
                                            )}
                                            <InputError
                                                message={
                                                    errors.ai_evaluation ??
                                                    errors.scope ??
                                                    errors.external_opt_in
                                                }
                                            />
                                        </div>
                                    )}
                                </Form>
                            </>
                        )}
                    </CardContent>
                </Card>
                {runs.length > 0 && (
                    <nav
                        aria-label={t('research.ai_runs')}
                        className="flex flex-wrap gap-2"
                    >
                        {runs.map((r) => (
                            <Button
                                key={r.id}
                                variant={
                                    r.id === run?.id ? 'secondary' : 'outline'
                                }
                                asChild
                            >
                                <Link
                                    href={`${endpoints.index}?mode=automatic&run=${r.id}`}
                                >
                                    #{r.id} · {r.model} · {r.scope} ·{' '}
                                    {t(`research.ai_status_${r.status}`)}
                                </Link>
                            </Button>
                        ))}
                    </nav>
                )}
                {evaluation && run && (
                    <>
                        {run.scope === 'diagnostic' && (
                            <Alert>
                                <AlertDescription>
                                    {t('research.ai_diagnostic_warning')}
                                </AlertDescription>
                            </Alert>
                        )}
                        <Card>
                            <CardHeader>
                                <CardTitle className="flex items-center gap-2">
                                    {active && <Spinner aria-hidden="true" />}
                                    {t('research.ai_progress')} ·{' '}
                                    {t(`research.ai_status_${run.status}`)}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <p className="text-sm break-all">
                                    {run.provider} · {run.model} ·{' '}
                                    {run.prompt_version} ·{' '}
                                    {t('research.rubric')} {run.rubric_version}
                                </p>
                                {run.provider_identity && (
                                    <p className="font-mono text-xs break-all text-muted-foreground">
                                        {JSON.stringify(run.provider_identity)}
                                    </p>
                                )}
                                <div
                                    role="progressbar"
                                    aria-label={t('research.ai_progress')}
                                    aria-valuemin={0}
                                    aria-valuemax={run.counts.total}
                                    aria-valuenow={
                                        run.counts.completed + run.counts.failed
                                    }
                                    className="h-2 overflow-hidden rounded-full bg-muted"
                                >
                                    <div
                                        className="h-full bg-primary transition-all"
                                        style={{ width: `${progress}%` }}
                                    />
                                </div>
                                <p className="text-sm">
                                    {run.counts.completed + run.counts.failed}/
                                    {run.counts.total} · {progress}%
                                </p>
                                <dl className="grid gap-3 text-sm sm:grid-cols-3 lg:grid-cols-5">
                                    {(
                                        [
                                            'completed',
                                            'failed',
                                            'running',
                                            'pending',
                                        ] as const
                                    ).map((key) => (
                                        <div key={key}>
                                            <dt className="text-muted-foreground">
                                                {t(`research.ai_status_${key}`)}
                                            </dt>
                                            <dd>{run.counts[key]}</dd>
                                        </div>
                                    ))}
                                    <div>
                                        <dt className="text-muted-foreground">
                                            {t('research.ai_needs_review')}
                                        </dt>
                                        <dd>
                                            {
                                                evaluation.summary
                                                    .needs_human_review
                                            }
                                        </dd>
                                    </div>
                                </dl>
                                <p className="text-xs text-muted-foreground">
                                    {t(
                                        'research.ai_excluded_cases',
                                        run.case_counts,
                                    )}
                                </p>
                                <div className="flex flex-wrap gap-2">
                                    {run.status === 'running' &&
                                        endpoints.pause && (
                                            <Form
                                                action={endpoints.pause}
                                                method="post"
                                            >
                                                {({ processing }) => (
                                                    <Button
                                                        variant="outline"
                                                        disabled={processing}
                                                    >
                                                        {t('research.ai_pause')}
                                                    </Button>
                                                )}
                                            </Form>
                                        )}
                                    {run.status !== 'completed' &&
                                        endpoints.resume && (
                                            <Form
                                                action={endpoints.resume}
                                                method="post"
                                            >
                                                {({ processing, errors }) => (
                                                    <>
                                                        <Button
                                                            variant="outline"
                                                            disabled={
                                                                processing ||
                                                                run.in_flight >
                                                                    0
                                                            }
                                                        >
                                                            {t(
                                                                'research.ai_resume',
                                                            )}
                                                        </Button>
                                                        <InputError
                                                            message={
                                                                errors.ai_evaluation
                                                            }
                                                        />
                                                    </>
                                                )}
                                            </Form>
                                        )}
                                    {endpoints.export && (
                                        <Button variant="outline" asChild>
                                            <a href={endpoints.export}>
                                                {t('research.ai_export')}
                                            </a>
                                        </Button>
                                    )}
                                </div>
                                <p className="text-xs text-muted-foreground">
                                    {t('research.ai_pause_help')}
                                </p>
                                {run.stale_running > 0 && (
                                    <Alert>
                                        <AlertDescription>
                                            {t('research.ai_stale_claims', {
                                                count: run.stale_running,
                                            })}
                                        </AlertDescription>
                                    </Alert>
                                )}
                                <p className="text-xs text-muted-foreground">
                                    {t('research.ai_usage', {
                                        input: evaluation.summary.usage
                                            .input_tokens,
                                        output: evaluation.summary.usage
                                            .output_tokens,
                                        unknown:
                                            evaluation.summary.usage
                                                .unknown_usage_calls,
                                    })}{' '}
                                    · {t('research.ai_cost')}:{' '}
                                    {evaluation.summary.usage.unpriced_calls > 0
                                        ? '—'
                                        : `$${evaluation.summary.usage.estimated_cost_usd?.toFixed(6)}`}
                                </p>
                            </CardContent>
                        </Card>
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {t('research.ai_results')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <p className="text-sm text-muted-foreground">
                                    {t('research.ai_results_help')}
                                </p>
                                <p className="text-sm text-muted-foreground">
                                    {t('research.ai_recovered_help')}
                                </p>
                                <div className="overflow-x-auto">
                                    <table className="w-full text-left text-sm">
                                        <thead>
                                            <tr>
                                                <th className="p-2">
                                                    {t('research.correctness')}
                                                </th>
                                                <th className="p-2">
                                                    {t('research.ai_only')}
                                                </th>
                                                <th className="p-2">
                                                    {t(
                                                        'research.ai_original_protocol',
                                                    )}
                                                </th>
                                                <th className="p-2">
                                                    {t(
                                                        'research.ai_recovered_protocol',
                                                    )}
                                                </th>
                                                <th className="p-2">
                                                    {t(
                                                        'research.ai_human_verified',
                                                    )}
                                                </th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            {[0, 1, 2].map((score) => (
                                                <tr
                                                    key={score}
                                                    className="border-t"
                                                >
                                                    <td className="p-2">
                                                        {score}
                                                    </td>
                                                    <td className="p-2">
                                                        {
                                                            evaluation.summary
                                                                .ai_only
                                                                .score_counts[
                                                                score
                                                            ]
                                                        }
                                                    </td>
                                                    <td className="p-2">
                                                        {
                                                            evaluation.summary
                                                                .ai_only
                                                                .original_protocol_score_counts[
                                                                score
                                                            ]
                                                        }
                                                    </td>
                                                    <td className="p-2">
                                                        {
                                                            evaluation.summary
                                                                .ai_only
                                                                .recovered_score_counts[
                                                                score
                                                            ]
                                                        }
                                                    </td>
                                                    <td className="p-2">
                                                        {
                                                            evaluation.summary
                                                                .human_verified
                                                                .score_counts[
                                                                score
                                                            ]
                                                        }
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                                <p className="text-sm">
                                    {t('research.ai_agreement', {
                                        n: evaluation.summary
                                            .agreement_all_reviewed.n,
                                        agreement: percent(
                                            evaluation.summary
                                                .agreement_all_reviewed
                                                .exact_agreement,
                                        ),
                                        disagreements:
                                            evaluation.summary
                                                .agreement_all_reviewed
                                                .disagreements,
                                    })}
                                </p>
                                <p className="text-sm">
                                    {t('research.ai_sample_agreement', {
                                        n: evaluation.summary
                                            .agreement_validation_sample.n,
                                        agreement: percent(
                                            evaluation.summary
                                                .agreement_validation_sample
                                                .exact_agreement,
                                        ),
                                    })}
                                </p>
                                <p className="text-xs text-muted-foreground">
                                    {t('research.ai_kappa')}:{' '}
                                    {evaluation.summary.agreement_validation_sample.quadratic_weighted_kappa?.toFixed(
                                        3,
                                    ) ?? '—'}{' '}
                                    · {t('research.fact_coverage')}:{' '}
                                    {percent(
                                        evaluation.summary
                                            .agreement_validation_sample
                                            .fact_agreement,
                                    )}
                                </p>
                            </CardContent>
                        </Card>
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {t('research.ai_validation_sample')}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                <p className="text-sm text-muted-foreground">
                                    {t('research.ai_sample_help')}
                                </p>
                                {run.sample ? (
                                    <div className="space-y-2 text-sm">
                                        <p>
                                            {t('research.ai_sample_size')}:{' '}
                                            {run.sample.size} · seed{' '}
                                            {run.sample.seed}
                                        </p>
                                        {Object.entries(
                                            run.sample.coverage,
                                        ).map(([axis, c]) => (
                                            <p key={axis}>
                                                {t(`research.ai_axis_${axis}`)}:{' '}
                                                {c.covered}/{c.available}
                                            </p>
                                        ))}
                                    </div>
                                ) : (
                                    endpoints.sample && (
                                        <Form
                                            action={endpoints.sample}
                                            method="post"
                                        >
                                            {({ processing, errors }) => (
                                                <div className="flex flex-wrap items-end gap-3">
                                                    <label className="text-sm">
                                                        {t(
                                                            'research.ai_sample_size',
                                                        )}
                                                        <input
                                                            className={`${inputClass} ml-2 w-24`}
                                                            type="number"
                                                            name="size"
                                                            min={1}
                                                            max={1000}
                                                            defaultValue={24}
                                                        />
                                                    </label>
                                                    <label className="text-sm">
                                                        Seed
                                                        <input
                                                            className={`${inputClass} ml-2 w-24`}
                                                            type="number"
                                                            name="seed"
                                                            min={0}
                                                            defaultValue={42}
                                                        />
                                                    </label>
                                                    <Button
                                                        variant="outline"
                                                        disabled={
                                                            processing ||
                                                            ![
                                                                'completed',
                                                                'completed_with_failures',
                                                            ].includes(
                                                                run.status,
                                                            )
                                                        }
                                                    >
                                                        {t(
                                                            'research.ai_draw_sample',
                                                        )}
                                                    </Button>
                                                    <InputError
                                                        message={
                                                            errors.ai_evaluation ??
                                                            errors.size ??
                                                            errors.seed
                                                        }
                                                    />
                                                </div>
                                            )}
                                        </Form>
                                    )
                                )}
                            </CardContent>
                        </Card>
                        <nav
                            className="flex flex-wrap gap-2"
                            aria-label={t('research.ai_filter')}
                        >
                            {['all', 'sample', 'review'].map((filter) => (
                                <Button
                                    key={filter}
                                    variant={
                                        evaluation.pagination.filter === filter
                                            ? 'secondary'
                                            : 'outline'
                                    }
                                    asChild
                                >
                                    <Link href={link(filter)}>
                                        {t(`research.ai_filter_${filter}`)}
                                    </Link>
                                </Button>
                            ))}
                        </nav>
                        {evaluation.items.map((item) => (
                            <GradeCard
                                key={`${run.id}-${item.id}`}
                                item={item}
                                endpoint={
                                    endpoints.review?.replace(
                                        '__ITEM__',
                                        String(item.id),
                                    ) ?? ''
                                }
                            />
                        ))}
                        <nav
                            className="flex items-center gap-4"
                            aria-label={t('research.ai_pages')}
                        >
                            {evaluation.pagination.page > 1 && (
                                <Link
                                    href={link(
                                        evaluation.pagination.filter,
                                        evaluation.pagination.page - 1,
                                    )}
                                >
                                    {t('research.ai_previous')}
                                </Link>
                            )}
                            <span className="text-sm">
                                {evaluation.pagination.page}/
                                {evaluation.pagination.pages} ·{' '}
                                {evaluation.pagination.total}
                            </span>
                            {evaluation.pagination.page <
                                evaluation.pagination.pages && (
                                <Link
                                    href={link(
                                        evaluation.pagination.filter,
                                        evaluation.pagination.page + 1,
                                    )}
                                >
                                    {t('research.ai_next')}
                                </Link>
                            )}
                        </nav>
                    </>
                )}
            </main>
        </>
    );
}

function GradeCard({
    item,
    endpoint,
}: {
    item: EvaluationItem;
    endpoint: string;
}) {
    const { t } = useTranslations();
    const facts = item.input.required_facts ?? [];
    const form = useForm({
        decision: 'accept',
        score: item.latest_review?.score ?? item.score,
        fact_coverage:
            item.latest_review?.payload.fact_coverage.length === facts.length
                ? item.latest_review.payload.fact_coverage
                : facts.map(
                      (_, i) =>
                          item.result?.required_facts_satisfied.includes(i) ??
                          false,
                  ),
        notes: item.latest_review?.payload.notes ?? '',
    });

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex flex-wrap items-center gap-2 text-base">
                    {item.case_identifier.slice(0, 12)}
                    <Badge variant="outline">
                        {t(`research.ai_status_${item.status}`)}
                    </Badge>
                    {item.sampled && (
                        <Badge>{t('research.ai_filter_sample')}</Badge>
                    )}
                    {item.inference_recovery && (
                        <Badge variant="outline">
                            {t('research.ai_recovered_protocol')}
                        </Badge>
                    )}
                    {item.needs_human_review && (
                        <Badge variant="destructive">
                            {t('research.ai_needs_review')}
                        </Badge>
                    )}
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-4 text-sm">
                {item.safe_error && <InputError message={item.safe_error} />}
                {item.input.question && (
                    <p className="break-words whitespace-pre-wrap">
                        {item.input.question}
                    </p>
                )}
                {item.result && (
                    <>
                        <p>
                            <strong>
                                {t('research.ai_automatic_score')}: {item.score}
                                /2
                            </strong>{' '}
                            · {t('research.ai_uncertainty')}:{' '}
                            {item.result.uncertainty}
                        </p>
                        <p className="break-words whitespace-pre-wrap">
                            {item.result.explanation}
                        </p>
                        <ol className="list-inside list-decimal space-y-1">
                            {facts.map((fact, i) => (
                                <li key={i} className="break-words">
                                    {item.result?.required_facts_satisfied.includes(
                                        i,
                                    )
                                        ? '✓ '
                                        : '✗ '}
                                    {fact}
                                </li>
                            ))}
                        </ol>
                        {item.result.incorrect_or_unsupported_claims.length >
                            0 && (
                            <div>
                                <h3 className="font-medium">
                                    {t('research.ai_unsupported_claims')}
                                </h3>
                                <ul className="list-inside list-disc">
                                    {item.result.incorrect_or_unsupported_claims.map(
                                        (claim, i) => (
                                            <li key={i} className="break-words">
                                                {claim}
                                            </li>
                                        ),
                                    )}
                                </ul>
                            </div>
                        )}
                        <details>
                            <summary className="cursor-pointer font-medium">
                                {t('research.ai_compare_evidence')}
                            </summary>
                            <div className="mt-3 space-y-4">
                                <h3 className="font-medium">
                                    {t('research.verified_reference_answer')}
                                </h3>
                                <p className="break-words whitespace-pre-wrap">
                                    {item.input.reference_answer}
                                </p>
                                <h3 className="font-medium">
                                    {t('research.generated_answer')}
                                </h3>
                                <pre className="max-h-96 overflow-auto rounded border bg-muted/40 p-3 break-words whitespace-pre-wrap">
                                    {item.input.generated_answer}
                                </pre>
                                {item.input.ground_truth_evidence?.map(
                                    (span, i) => (
                                        <div key={i}>
                                            <p className="font-mono text-xs break-all">
                                                {span.path}:{span.start_line}–
                                                {span.end_line}
                                            </p>
                                            <pre className="max-h-80 overflow-auto rounded border bg-muted/40 p-3 break-words whitespace-pre-wrap">
                                                {span.lines.join('\n')}
                                            </pre>
                                        </div>
                                    ),
                                )}
                            </div>
                        </details>
                        {item.human && (
                            <p>
                                {t('research.ai_human_grade')}:{' '}
                                {item.human.score ?? t('research.ai_uncertain')}{' '}
                                · {item.human.reviewer} ·{' '}
                                {item.human.source === 'original_manual'
                                    ? t('research.ai_original_manual')
                                    : t('research.ai_validation_review')}
                            </p>
                        )}
                        <form
                            onSubmit={(event) => {
                                event.preventDefault();
                                form.post(endpoint, { preserveScroll: true });
                            }}
                            className="space-y-3 border-t pt-4"
                        >
                            <label className="flex flex-wrap items-center gap-3">
                                {t('research.ai_human_decision')}
                                <select
                                    className={inputClass}
                                    value={form.data.decision}
                                    onChange={(event) =>
                                        form.setData(
                                            'decision',
                                            event.target.value,
                                        )
                                    }
                                >
                                    <option value="accept">
                                        {t('research.ai_accept')}
                                    </option>
                                    <option value="correct">
                                        {t('research.ai_correct')}
                                    </option>
                                    <option value="uncertain">
                                        {t('research.ai_uncertain')}
                                    </option>
                                </select>
                            </label>
                            {form.data.decision === 'correct' && (
                                <fieldset className="space-y-3">
                                    <legend>
                                        {t('research.ai_correction')}
                                    </legend>
                                    <label>
                                        {t('research.correctness')}{' '}
                                        <select
                                            className={inputClass}
                                            value={form.data.score ?? ''}
                                            onChange={(event) =>
                                                form.setData(
                                                    'score',
                                                    Number(event.target.value),
                                                )
                                            }
                                        >
                                            {[0, 1, 2].map((score) => (
                                                <option
                                                    key={score}
                                                    value={score}
                                                >
                                                    {t(
                                                        `research.correctness_${score}`,
                                                    )}
                                                </option>
                                            ))}
                                        </select>
                                    </label>
                                    {facts.map((fact, i) => (
                                        <label
                                            key={i}
                                            className="flex items-start gap-2"
                                        >
                                            <input
                                                type="checkbox"
                                                checked={
                                                    form.data.fact_coverage[i]
                                                }
                                                onChange={(event) =>
                                                    form.setData(
                                                        'fact_coverage',
                                                        form.data.fact_coverage.map(
                                                            (v, index) =>
                                                                index === i
                                                                    ? event
                                                                          .target
                                                                          .checked
                                                                    : v,
                                                        ),
                                                    )
                                                }
                                                className="mt-1"
                                            />
                                            {fact}
                                        </label>
                                    ))}
                                </fieldset>
                            )}
                            <label className="block space-y-1">
                                {t('research.evaluation_notes')}
                                <textarea
                                    className={`${inputClass} block min-h-20 w-full`}
                                    maxLength={8000}
                                    value={form.data.notes}
                                    onChange={(event) =>
                                        form.setData(
                                            'notes',
                                            event.target.value,
                                        )
                                    }
                                />
                            </label>
                            <InputError
                                message={Object.values(form.errors)[0]}
                            />
                            <Button disabled={form.processing}>
                                {t('research.ai_save_review')}
                            </Button>
                        </form>
                        <p className="font-mono text-xs break-all text-muted-foreground">
                            {item.evaluated_at} · {item.prompt_hash}
                        </p>
                    </>
                )}
            </CardContent>
        </Card>
    );
}

type AssistedItem = {
    id: number;
    case_identifier: string;
    answer_id: string;
    phase: string;
    status: string;
    evaluated_at: string | null;
    human_validated: boolean;
    sampled?: boolean;
    latest_review?: {
        decision: string;
        score: number | null;
        status: string;
        reviewer_id: number;
        reviewer: string | null;
        created_at: string;
        payload: { notes: string; fact_coverage: boolean[] };
    } | null;
    input: EvaluationItem['input'] & {
        revision_id: number;
        revision_fingerprint: string;
        verification: {
            verified: boolean;
            verified_by: string;
            verified_at: string;
            method: string;
        };
        unavailable_evidence: {
            path: string;
            start_line: number;
            end_line: number;
            reason: string;
        }[];
        rubric: { question_rubric: Record<string, unknown> | null };
    };
    grade: {
        score: number;
        fact_coverage: boolean[];
        rationale: string;
        needs_human_review: boolean;
        review_reason: string;
        evaluator: string;
        origin: string;
        rubric_version: string;
    } | null;
};
type Assisted = {
    error: string | null;
    base: string;
    human: string;
    rubric: {
        version: string;
        scores: string[];
        source: string;
        fact_rule: string;
        missing_rules: string;
    };
    runs: { id: number; evaluator: string }[];
    preview: { items: AssistedItem[]; page: number; total: number } | null;
    evaluation: {
        run: {
            id: number;
            evaluator: string;
            rubric_version: string;
            origin: string;
        };
        counts: {
            total: number;
            completed: number;
            pilot_total: number;
            pilot_saved: number;
        };
        human_review: {
            reviewed: number;
            remaining: number;
            flagged_total: number;
            flagged_reviewed: number;
            flagged_remaining: number;
            needs_human_review: number;
            sample: { size: number; reviewed: number; remaining: number };
            agreement_all_reviewed: Agreement;
            agreement_validation_sample: Agreement;
        };
        items: AssistedItem[];
        pagination: {
            page: number;
            pages: number;
            total: number;
            filter: string;
        };
    } | null;
};

function AssistedEvaluation({
    project,
    experiment,
    assisted: a,
}: Pick<Props, 'project' | 'experiment'> & { assisted: Assisted }) {
    const { t } = useTranslations();
    const e = a.evaluation;
    const campaign = useForm({ mode: 'assisted', evaluator: '' });
    const url = (filter: string, page = 1) =>
        a.base + '?run=' + e?.run.id + '&filter=' + filter + '&page=' + page;

    return (
        <>
            <Head title={'AI-assisted · ' + project.name} />
            <main className="flex min-w-0 flex-1 flex-col gap-6 p-4 md:p-6">
                <header className="flex flex-wrap items-center justify-between gap-3">
                    <h1 className="text-2xl font-semibold">
                        AI-assisted · {t('research.experiment')} #
                        {experiment.id}
                    </h1>
                    <Button variant="outline" asChild>
                        <Link href={a.human}>{t('research.evaluation')}</Link>
                    </Button>
                </header>
                <Alert>
                    <AlertDescription>
                        {t('research.ai_browser_help')}
                    </AlertDescription>
                </Alert>
                {a.error && (
                    <Alert variant="destructive">
                        <AlertDescription>{a.error}</AlertDescription>
                    </Alert>
                )}
                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('research.rubric')} {a.rubric.version}
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-3 text-sm">
                        <p className="text-muted-foreground">
                            {a.rubric.source}
                        </p>
                        <ol start={0} className="list-decimal space-y-2 pl-6">
                            {Object.values(a.rubric.scores).map((score, i) => (
                                <li key={i}>{score}</li>
                            ))}
                        </ol>
                        <p className="whitespace-pre-wrap">
                            {a.rubric.fact_rule}
                        </p>
                        <Alert>
                            <AlertDescription>
                                {a.rubric.missing_rules}
                            </AlertDescription>
                        </Alert>
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>
                            {t('research.ai_browser_campaign')}
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <form
                            className="flex flex-wrap items-end gap-3"
                            onSubmit={(event) => {
                                event.preventDefault();
                                campaign.post(a.base);
                            }}
                        >
                            <label className="space-y-1 text-sm">
                                <span className="block">
                                    {t('research.ai_browser_evaluator')}
                                </span>
                                <input
                                    required
                                    maxLength={128}
                                    className={inputClass}
                                    value={campaign.data.evaluator}
                                    onChange={(event) =>
                                        campaign.setData(
                                            'evaluator',
                                            event.target.value,
                                        )
                                    }
                                />
                            </label>
                            <Button disabled={campaign.processing || !!a.error}>
                                {t('research.ai_browser_start')}
                            </Button>
                            <InputError
                                message={
                                    campaign.errors.evaluator ??
                                    campaign.errors.mode ??
                                    (campaign.errors as Record<string, string>)
                                        .ai_evaluation
                                }
                            />
                        </form>
                        <p className="mt-3 text-sm text-muted-foreground">
                            {t('research.ai_browser_pilot_help')}
                        </p>
                    </CardContent>
                </Card>
                <nav
                    className="flex flex-wrap gap-2"
                    aria-label={t('research.ai_runs')}
                >
                    {a.runs.map((run) => (
                        <Button
                            key={run.id}
                            variant={
                                run.id === e?.run.id ? 'secondary' : 'outline'
                            }
                            asChild
                        >
                            <Link href={a.base + '?run=' + run.id}>
                                #{run.id} · {run.evaluator}
                            </Link>
                        </Button>
                    ))}
                </nav>
                {!e && a.preview && (
                    <>
                        <p className="text-sm text-muted-foreground">
                            {t('research.ai_browser_preview_help')}
                        </p>
                        {a.preview.items.map((item) => (
                            <AssistedCard
                                key={item.case_identifier}
                                item={item}
                                evaluator=""
                                rubric={a.rubric.version}
                                endpoint=""
                                preview
                            />
                        ))}
                        <nav
                            className="flex items-center gap-4"
                            aria-label={t('research.ai_pages')}
                        >
                            {a.preview.page > 1 && (
                                <Link
                                    href={
                                        a.base + '?page=' + (a.preview.page - 1)
                                    }
                                >
                                    {t('research.ai_previous')}
                                </Link>
                            )}
                            <span>
                                {a.preview.page}/{a.preview.total}
                            </span>
                            {a.preview.page < a.preview.total && (
                                <Link
                                    href={
                                        a.base + '?page=' + (a.preview.page + 1)
                                    }
                                >
                                    {t('research.ai_next')}
                                </Link>
                            )}
                        </nav>
                    </>
                )}
                {e && (
                    <>
                        <Card>
                            <CardContent className="space-y-3 pt-6 text-sm">
                                <p>
                                    {e.run.origin} · {e.run.evaluator} ·{' '}
                                    {t('research.rubric')}{' '}
                                    {e.run.rubric_version}
                                </p>
                                <p role="status">
                                    {t('research.ai_browser_saved')}:{' '}
                                    {e.counts.completed}/{e.counts.total} ·{' '}
                                    {t('research.ai_browser_pilot')}:{' '}
                                    {e.counts.pilot_saved}/
                                    {e.counts.pilot_total}
                                </p>
                                <h2 className="font-semibold">
                                    {t('research.ai_human_review')}
                                </h2>
                                <p role="status">
                                    {t('research.ai_human_progress', {
                                        reviewed: e.human_review.reviewed,
                                        remaining: e.human_review.remaining,
                                    })}
                                </p>
                                <p>
                                    {t('research.ai_human_flagged_progress', {
                                        reviewed:
                                            e.human_review.flagged_reviewed,
                                        total: e.human_review.flagged_total,
                                        remaining:
                                            e.human_review.flagged_remaining,
                                    })}
                                </p>
                                <p>
                                    {t('research.ai_human_sample_progress', {
                                        reviewed:
                                            e.human_review.sample.reviewed,
                                        total: e.human_review.sample.size,
                                        remaining:
                                            e.human_review.sample.remaining,
                                    })}
                                </p>
                                <p className="text-muted-foreground">
                                    {t('research.ai_human_sample_help')}
                                </p>
                                <p>
                                    {t('research.ai_agreement', {
                                        n: e.human_review.agreement_all_reviewed
                                            .n,
                                        agreement: percent(
                                            e.human_review
                                                .agreement_all_reviewed
                                                .exact_agreement,
                                        ),
                                        disagreements:
                                            e.human_review
                                                .agreement_all_reviewed
                                                .disagreements,
                                    })}
                                </p>
                                <p>
                                    {t('research.ai_sample_agreement', {
                                        n: e.human_review
                                            .agreement_validation_sample.n,
                                        agreement: percent(
                                            e.human_review
                                                .agreement_validation_sample
                                                .exact_agreement,
                                        ),
                                    })}
                                </p>
                                <p className="text-muted-foreground">
                                    {t('research.ai_browser_analysis_export')}
                                </p>
                                <div className="flex flex-wrap gap-3">
                                    {['completed', 'pilot'].flatMap((filter) =>
                                        ['json', 'csv'].map((format) => (
                                            <Button
                                                key={filter + format}
                                                variant="outline"
                                                asChild
                                            >
                                                <a
                                                    href={
                                                        a.base +
                                                        '/' +
                                                        e.run.id +
                                                        '/export?format=' +
                                                        format +
                                                        '&filter=' +
                                                        filter
                                                    }
                                                >
                                                    {t(
                                                        'research.ai_browser_' +
                                                            filter,
                                                    )}{' '}
                                                    · {format.toUpperCase()}
                                                </a>
                                            </Button>
                                        )),
                                    )}
                                </div>
                            </CardContent>
                        </Card>
                        <nav
                            className="flex flex-wrap gap-2"
                            aria-label={t('research.ai_filter')}
                        >
                            {[
                                'review',
                                'sample',
                                'reviewed',
                                'pilot',
                                'pending',
                                'completed',
                                'all',
                            ].map((filter) => (
                                <Button
                                    key={filter}
                                    variant={
                                        filter === e.pagination.filter
                                            ? 'secondary'
                                            : 'outline'
                                    }
                                    asChild
                                >
                                    <Link href={url(filter)}>
                                        {t('research.ai_browser_' + filter)}
                                        {filter === 'review' &&
                                            ` (${e.human_review.needs_human_review})`}
                                    </Link>
                                </Button>
                            ))}
                        </nav>
                        {e.items.map((item) => (
                            <AssistedCard
                                key={e.run.id + ':' + item.id}
                                item={item}
                                evaluator={e.run.evaluator}
                                rubric={e.run.rubric_version}
                                endpoint={
                                    a.base +
                                    '/' +
                                    e.run.id +
                                    '/grades/' +
                                    item.id
                                }
                                reviewEndpoint={`${a.base}/${e.run.id}/reviews/${item.id}`}
                            />
                        ))}
                        {e.items.length === 0 && (
                            <p role="status">
                                {t('research.ai_browser_empty')}
                            </p>
                        )}
                        <nav
                            className="flex items-center gap-4"
                            aria-label={t('research.ai_pages')}
                        >
                            {e.pagination.page > 1 && (
                                <Link
                                    href={url(
                                        e.pagination.filter,
                                        e.pagination.page - 1,
                                    )}
                                >
                                    {t('research.ai_previous')}
                                </Link>
                            )}
                            <span>
                                {e.pagination.page}/{e.pagination.pages} ·{' '}
                                {e.pagination.total}
                            </span>
                            {e.pagination.page < e.pagination.pages && (
                                <Link
                                    href={url(
                                        e.pagination.filter,
                                        e.pagination.page + 1,
                                    )}
                                >
                                    {t('research.ai_next')}
                                </Link>
                            )}
                        </nav>
                    </>
                )}
            </main>
        </>
    );
}

function AssistedCard({
    item,
    evaluator,
    rubric,
    endpoint,
    reviewEndpoint,
    preview = false,
}: {
    item: AssistedItem;
    evaluator: string;
    rubric: string;
    endpoint: string;
    reviewEndpoint?: string;
    preview?: boolean;
}) {
    const { t } = useTranslations();
    const facts = item.input.required_facts ?? [];
    const form = useForm({
        evaluator,
        rubric_version: rubric,
        answer_id: item.answer_id,
        score: '',
        fact_coverage: facts.map(() => ''),
        rationale: '',
        needs_human_review: '',
        review_reason: '',
    });
    const grade = item.grade;
    const complete =
        form.data.score !== '' &&
        form.data.fact_coverage.every((value) => value !== '') &&
        form.data.needs_human_review !== '';

    return (
        <Card>
            <CardHeader>
                <CardTitle className="space-y-2 text-sm">
                    <p className="font-mono break-all">
                        {t('research.ai_browser_case')}: {item.case_identifier}
                    </p>
                    <p className="font-mono break-all">
                        {t('research.ai_browser_answer_id')}: {item.answer_id}
                    </p>
                    <Badge variant="outline">
                        {t('research.ai_browser_' + item.phase)}
                    </Badge>
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-5 text-sm">
                <section>
                    <h2 className="font-semibold">
                        {t('research.ai_browser_question')}
                    </h2>
                    <p className="whitespace-pre-wrap">{item.input.question}</p>
                </section>
                <section>
                    <h2 className="font-semibold">
                        {t('research.ai_browser_reference')}
                    </h2>
                    <p className="whitespace-pre-wrap">
                        {item.input.reference_answer}
                    </p>
                    <p className="mt-2 text-muted-foreground">
                        {item.input.verification.method} ·{' '}
                        {String(item.input.verification.verified)} ·{' '}
                        {item.input.verification.verified_by} ·{' '}
                        {item.input.verification.verified_at}
                    </p>
                </section>
                {item.input.rubric.question_rubric && (
                    <pre className="overflow-x-auto whitespace-pre-wrap">
                        {JSON.stringify(
                            item.input.rubric.question_rubric,
                            null,
                            2,
                        )}
                    </pre>
                )}
                <section className="space-y-3">
                    <h2 className="font-semibold">
                        {t('research.ai_browser_evidence')} · Revision{' '}
                        {item.input.revision_id}
                    </h2>
                    <p className="font-mono text-xs break-all">
                        SHA-256: {item.input.revision_fingerprint}
                    </p>
                    <p className="text-muted-foreground">
                        {t('research.ai_browser_evidence_help')}
                    </p>
                    {item.input.ground_truth_evidence?.map((span, i) => (
                        <div key={i}>
                            <p className="font-mono break-all">
                                {span.path}:{span.start_line}–{span.end_line}
                            </p>
                            <pre className="max-h-96 overflow-auto rounded-md border bg-muted/30 p-3 text-xs">
                                {span.lines
                                    .map(
                                        (line, offset) =>
                                            span.start_line +
                                            offset +
                                            ': ' +
                                            line,
                                    )
                                    .join('\n')}
                            </pre>
                        </div>
                    ))}
                    {item.input.unavailable_evidence.map((span, i) => (
                        <Alert key={i} variant="destructive">
                            <AlertDescription>
                                {t('research.ai_browser_unavailable')}:{' '}
                                {span.path}:{span.start_line}–{span.end_line} ·{' '}
                                {span.reason}
                            </AlertDescription>
                        </Alert>
                    ))}
                    {!item.input.ground_truth_evidence?.length &&
                        !item.input.unavailable_evidence.length && (
                            <Alert variant="destructive">
                                <AlertDescription>
                                    {t('research.ai_browser_unavailable')}
                                </AlertDescription>
                            </Alert>
                        )}
                </section>
                <section>
                    <h2 className="font-semibold">
                        {t('research.ai_browser_answer')}
                    </h2>
                    <pre className="overflow-x-auto rounded-md border bg-muted/30 p-4 font-sans whitespace-pre-wrap">
                        {item.input.generated_answer}
                    </pre>
                </section>
                {grade ? (
                    <section className="space-y-3" role="status">
                        <h2 className="font-semibold">
                            {t('research.ai_browser_saved')} · {grade.score}/2
                        </h2>
                        <p>
                            {grade.origin} · {grade.evaluator} ·{' '}
                            {grade.rubric_version} · {item.evaluated_at}
                        </p>
                        <ol className="list-decimal space-y-2 pl-5">
                            {facts.map((fact, index) => (
                                <li key={index}>
                                    {fact} ·{' '}
                                    {String(grade.fact_coverage[index])}
                                </li>
                            ))}
                        </ol>
                        <p className="whitespace-pre-wrap">{grade.rationale}</p>
                        <p>
                            needs_human_review:{' '}
                            {String(grade.needs_human_review)}
                        </p>
                        <p className="whitespace-pre-wrap">
                            {grade.review_reason}
                        </p>
                        {reviewEndpoint && (
                            <AssistedHumanReview
                                item={item}
                                endpoint={reviewEndpoint}
                            />
                        )}
                    </section>
                ) : preview ? (
                    <section>
                        <h2 className="font-semibold">
                            {t('research.ai_browser_facts')}
                        </h2>
                        <ol className="list-decimal space-y-2 pl-5">
                            {facts.map((fact, i) => (
                                <li key={i}>{fact}</li>
                            ))}
                        </ol>
                    </section>
                ) : (
                    <form
                        className="space-y-4"
                        onSubmit={(event) => {
                            event.preventDefault();
                            form.transform((data) => ({
                                ...data,
                                score: Number(data.score),
                                fact_coverage: data.fact_coverage.map(
                                    (value) => value === 'true',
                                ),
                                needs_human_review:
                                    data.needs_human_review === 'true',
                            }));
                            form.post(endpoint);
                        }}
                    >
                        <fieldset className="space-y-3">
                            <legend className="mb-2 font-semibold">
                                {t('research.ai_browser_facts')}
                            </legend>
                            {facts.map((fact, index) => (
                                <label
                                    key={index}
                                    className="flex flex-col items-start gap-2"
                                >
                                    <span>
                                        {index + 1}. {fact}
                                    </span>
                                    <select
                                        required
                                        className={inputClass}
                                        value={form.data.fact_coverage[index]}
                                        onChange={(event) =>
                                            form.setData(
                                                'fact_coverage',
                                                form.data.fact_coverage.map(
                                                    (value, i) =>
                                                        i === index
                                                            ? event.target.value
                                                            : value,
                                                ),
                                            )
                                        }
                                    >
                                        <option value="">
                                            {t('research.ai_browser_choose')}
                                        </option>
                                        <option value="true">
                                            {t('research.ai_browser_supported')}
                                        </option>
                                        <option value="false">
                                            {t('research.ai_browser_missing')}
                                        </option>
                                    </select>
                                </label>
                            ))}
                        </fieldset>
                        <label className="block space-y-1">
                            <span className="block">
                                {t('research.ai_browser_score')}
                            </span>
                            <select
                                required
                                className={inputClass}
                                value={form.data.score}
                                onChange={(event) =>
                                    form.setData('score', event.target.value)
                                }
                            >
                                <option value="">
                                    {t('research.ai_browser_choose')}
                                </option>
                                {[0, 1, 2].map((value) => (
                                    <option key={value} value={value}>
                                        {value}
                                    </option>
                                ))}
                            </select>
                        </label>
                        <label className="block space-y-1">
                            <span className="block">
                                {t('research.ai_browser_rationale')}
                            </span>
                            <textarea
                                required
                                maxLength={8000}
                                className={inputClass + ' min-h-28 w-full'}
                                value={form.data.rationale}
                                onChange={(event) =>
                                    form.setData(
                                        'rationale',
                                        event.target.value,
                                    )
                                }
                            />
                        </label>
                        <label className="block space-y-1">
                            <span className="block">needs_human_review</span>
                            <select
                                required
                                className={inputClass}
                                value={form.data.needs_human_review}
                                onChange={(event) =>
                                    form.setData(
                                        'needs_human_review',
                                        event.target.value,
                                    )
                                }
                            >
                                <option value="">
                                    {t('research.ai_browser_choose')}
                                </option>
                                <option value="true">true</option>
                                <option value="false">false</option>
                            </select>
                        </label>
                        <label className="block space-y-1">
                            <span className="block">
                                {t('research.ai_browser_review_reason')}
                            </span>
                            <textarea
                                required={
                                    form.data.needs_human_review === 'true'
                                }
                                maxLength={8000}
                                className={inputClass + ' min-h-20 w-full'}
                                value={form.data.review_reason}
                                onChange={(event) =>
                                    form.setData(
                                        'review_reason',
                                        event.target.value,
                                    )
                                }
                            />
                        </label>
                        {Object.entries(form.errors).map(([key, message]) => (
                            <InputError key={key} message={message} />
                        ))}
                        <Button disabled={form.processing || !complete}>
                            {t('research.ai_browser_save')}
                        </Button>
                    </form>
                )}
            </CardContent>
        </Card>
    );
}

function AssistedHumanReview({
    item,
    endpoint,
}: {
    item: AssistedItem;
    endpoint: string;
}) {
    const { t } = useTranslations();
    const form = useForm({
        decision: 'accept',
        score: '',
        fact_coverage: (item.input.required_facts ?? []).map(() => ''),
        notes: '',
    });
    const review = item.latest_review;
    const correcting = form.data.decision === 'correct';

    return (
        <section className="space-y-4 border-t pt-4">
            <h2 className="font-semibold">{t('research.ai_human_review')}</h2>
            <Badge variant={item.human_validated ? 'secondary' : 'outline'}>
                {item.human_validated
                    ? 'human_validated'
                    : t('research.ai_human_not_reviewed')}
            </Badge>
            {item.sampled && (
                <Badge variant="outline">
                    {t('research.ai_browser_sample')}
                </Badge>
            )}
            {review && (
                <div className="space-y-2" role="status">
                    <p>
                        {t('research.ai_human_grade')}: {review.score ?? '—'}/2
                        · {t(`research.ai_human_decision_${review.decision}`)}
                    </p>
                    <p>
                        {review.reviewer} (#{review.reviewer_id}) ·{' '}
                        {review.created_at}
                    </p>
                    <p className="whitespace-pre-wrap">
                        {review.payload.notes}
                    </p>
                </div>
            )}
            <form
                className="space-y-4"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.transform((data) => ({
                        ...data,
                        score:
                            data.decision === 'correct'
                                ? Number(data.score)
                                : null,
                        fact_coverage: data.fact_coverage.map(
                            (value) => value === 'true',
                        ),
                    }));
                    form.post(endpoint, { preserveScroll: true });
                }}
            >
                <label className="block space-y-1">
                    <span className="block">
                        {t('research.ai_human_decision')}
                    </span>
                    <select
                        className={inputClass}
                        value={form.data.decision}
                        onChange={(event) =>
                            form.setData('decision', event.target.value)
                        }
                    >
                        <option value="accept">
                            {t('research.ai_human_decision_accept')}
                        </option>
                        <option value="correct">
                            {t('research.ai_human_decision_correct')}
                        </option>
                    </select>
                </label>
                {correcting && (
                    <fieldset className="space-y-3">
                        <legend className="mb-2">
                            {t('research.ai_correction')}
                        </legend>
                        <label className="block space-y-1">
                            <span className="block">
                                {t('research.ai_browser_score')}
                            </span>
                            <select
                                required
                                className={inputClass}
                                value={form.data.score}
                                onChange={(event) =>
                                    form.setData('score', event.target.value)
                                }
                            >
                                <option value="">
                                    {t('research.ai_browser_choose')}
                                </option>
                                {[0, 1, 2].map((score) => (
                                    <option key={score} value={score}>
                                        {score}
                                    </option>
                                ))}
                            </select>
                        </label>
                        {(item.input.required_facts ?? []).map(
                            (fact, index) => (
                                <label key={index} className="block space-y-1">
                                    <span className="block">
                                        {index + 1}. {fact}
                                    </span>
                                    <select
                                        required
                                        className={inputClass}
                                        value={form.data.fact_coverage[index]}
                                        onChange={(event) =>
                                            form.setData(
                                                'fact_coverage',
                                                form.data.fact_coverage.map(
                                                    (value, i) =>
                                                        i === index
                                                            ? event.target.value
                                                            : value,
                                                ),
                                            )
                                        }
                                    >
                                        <option value="">
                                            {t('research.ai_browser_choose')}
                                        </option>
                                        <option value="true">
                                            {t('research.ai_browser_supported')}
                                        </option>
                                        <option value="false">
                                            {t('research.ai_browser_missing')}
                                        </option>
                                    </select>
                                </label>
                            ),
                        )}
                    </fieldset>
                )}
                <label className="block space-y-1">
                    <span className="block">
                        {t('research.ai_human_comment')}
                    </span>
                    <textarea
                        required={correcting}
                        maxLength={8000}
                        className={`${inputClass} min-h-24 w-full`}
                        value={form.data.notes}
                        onChange={(event) =>
                            form.setData('notes', event.target.value)
                        }
                    />
                </label>
                {Object.entries(form.errors).map(([key, message]) => (
                    <InputError key={key} message={message} />
                ))}
                <Button
                    disabled={
                        form.processing ||
                        (correcting &&
                            (form.data.score === '' ||
                                !form.data.notes.trim() ||
                                form.data.fact_coverage.some(
                                    (value) => value === '',
                                )))
                    }
                >
                    {t('research.ai_save_review')}
                </Button>
            </form>
        </section>
    );
}
