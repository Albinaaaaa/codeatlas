import { Head, Link } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTranslations } from '@/hooks/use-translations';
import {
    askConsentScope,
    buildAskPayload,
    firstProviderModel,
} from '@/lib/ask-provider';
import type { AskPayload, AskProvider } from '@/lib/ask-provider';
import type { ResearchProject } from '@/types/research';

type Revision = { id: number; identifier: string; fingerprint: string };
type HistoryQuestion = {
    id: string;
    question: string;
    model: string;
    provider: AskProvider;
    returned_model?: string | null;
    retrieval_method: string;
    retrieval_version: number;
    chunking_profile: string;
    status: Status;
    revision: string;
    created_at: string | null;
};
type Status =
    'queued' | 'preparing' | 'running' | 'completed' | 'incomplete' | 'failed';
type Detail = HistoryQuestion & {
    revision_fingerprint: string;
    started_at: string | null;
    completed_at: string | null;
    answer: string | null;
    retrieval_evidence: {
        status: 'sufficient' | 'partial' | 'ambiguous' | 'no_evidence';
        intent: string;
        entities: string[];
        alternatives: string[];
        missing: string[];
    } | null;
    sources: { source: string; content: string }[];
    selected_chunks: {
        path: string;
        start_line: number;
        end_line: number;
        chunk_id: string;
        selection_reason: string | null;
    }[];
    metrics: {
        estimated_prompt_tokens: number | null;
        actual_input_tokens: number | null;
        actual_output_tokens: number | null;
        actual_total_tokens: number | null;
        inference_duration_ns: number | null;
        inference_wall_ms: number | null;
    };
    completion: { status: string | null; stop_reason: string | null };
    safe_error: string | null;
};
type Props = {
    project: ResearchProject;
    viewedRevision?: {
        id: number;
        identifier: string;
        analysis_url: string;
        ask_available: boolean;
    } | null;
    configuration: {
        models: {
            id: string;
            name: string;
            description_key: string;
            provider: AskProvider;
            available: boolean;
            preview?: boolean;
            parameter_count: number | null;
            native_context?: number;
            native_output?: number;
            configured_limits: {
                source_context_tokens: number;
                max_output_tokens: number;
            };
        }[];
        groq_available: boolean;
        consent_version: string | null;
        default_model: string;
        methods: string[];
        default_retrieval_method: string;
        keyword_retrieval_version: number;
        chunking_profile: string;
    };
    endpoints: { history: string; store: string; detail: string };
};
type HistoryResponse = { revisions: Revision[]; questions: HistoryQuestion[] };

const terminalStatuses: Status[] = ['completed', 'incomplete', 'failed'];

async function readJson<T>(response: Response): Promise<T> {
    const body = await response.json().catch(() => ({}));

    if (!response.ok) {
        const error = new Error(
            body.message || `HTTP ${response.status}`,
        ) as Error & {
            status?: number;
            errors?: Record<string, string[]>;
        };
        error.status = response.status;
        error.errors = body.errors;

        throw error;
    }

    return body as T;
}

function detailUrl(template: string, id: string): string {
    return template.replace('__QUESTION__', encodeURIComponent(id));
}

export default function AskIndex({
    project,
    configuration,
    endpoints,
    viewedRevision,
}: Props) {
    const { t } = useTranslations();
    const [revisions, setRevisions] = useState<Revision[]>([]);
    const [history, setHistory] = useState<HistoryQuestion[]>([]);
    const [revisionId, setRevisionId] = useState(
        viewedRevision ? String(viewedRevision.id) : '',
    );
    const [model, setModel] = useState(configuration.default_model);
    const [provider, setProvider] = useState<AskProvider>('ollama');
    const [consent, setConsent] = useState<string | null>(null);
    const [method, setMethod] = useState(
        configuration.default_retrieval_method,
    );
    const [question, setQuestion] = useState('');
    const [detail, setDetail] = useState<Detail | null>(null);
    const [loadingHistory, setLoadingHistory] = useState(true);
    const [loadingDetail, setLoadingDetail] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState('');
    const [questionError, setQuestionError] = useState('');
    const [fieldErrors, setFieldErrors] = useState<Record<string, string[]>>(
        {},
    );
    const [retryAvailable, setRetryAvailable] = useState(false);
    const keyRef = useRef<string | null>(null);
    const advancedSettingsRef = useRef<HTMLDetailsElement>(null);
    const payloadRef = useRef<AskPayload | null>(null);
    const mountedRef = useRef(true);
    const draft = {
        provider,
        revision_id: Number(revisionId),
        question: question.trim(),
        model,
        retrieval_method: method,
    };
    const consentScope = configuration.consent_version
        ? askConsentScope(draft, project.id, configuration.consent_version)
        : null;

    const loadHistory = useCallback(
        async (signal?: AbortSignal) => {
            try {
                const response = await fetch(endpoints.history, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal,
                });
                const data = await readJson<HistoryResponse>(response);

                if (!signal?.aborted) {
                    setRevisions(data.revisions);
                    setHistory(data.questions);
                    setRevisionId((current) =>
                        viewedRevision
                            ? String(viewedRevision.id)
                            : current || String(data.revisions[0]?.id ?? ''),
                    );
                    const requestedId = new URLSearchParams(
                        window.location.search,
                    ).get('question');
                    const restored = data.questions.find(
                        (item) => item.id === requestedId,
                    );
                    const restoredRevision = data.revisions.find(
                        (item) => item.identifier === restored?.revision,
                    );

                    if (!viewedRevision && restoredRevision) {
                        setRevisionId(String(restoredRevision.id));
                    }
                }
            } catch (cause) {
                if (!signal?.aborted) {
                    setError(
                        cause instanceof Error ? cause.message : t('ask.error'),
                    );
                }
            } finally {
                if (!signal?.aborted) {
                    setLoadingHistory(false);
                }
            }
        },
        [endpoints.history, t, viewedRevision],
    );

    const loadDetail = useCallback(
        async (id: string, signal?: AbortSignal) => {
            setLoadingDetail(true);
            setError('');

            try {
                const response = await fetch(detailUrl(endpoints.detail, id), {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal,
                    cache: 'no-store',
                });
                const data = await readJson<Detail>(response);

                if (!signal?.aborted) {
                    setDetail(data);
                }
            } catch (cause) {
                if (!signal?.aborted) {
                    setError(
                        cause instanceof Error ? cause.message : t('ask.error'),
                    );
                }
            } finally {
                if (!signal?.aborted) {
                    setLoadingDetail(false);
                }
            }
        },
        [endpoints.detail, t],
    );

    useEffect(() => {
        mountedRef.current = true;
        const controller = new AbortController();
        const initialLoad = window.setTimeout(() => {
            void loadHistory(controller.signal);
            const initialId = new URLSearchParams(window.location.search).get(
                'question',
            );

            if (initialId) {
                void loadDetail(initialId, controller.signal);
            }
        }, 0);

        return () => {
            mountedRef.current = false;
            window.clearTimeout(initialLoad);
            controller.abort();
        };
    }, [loadDetail, loadHistory]);

    const activeDetailId = detail?.id;
    const activeDetailStatus = detail?.status;

    useEffect(() => {
        if (
            !activeDetailId ||
            !activeDetailStatus ||
            terminalStatuses.includes(activeDetailStatus)
        ) {
            return;
        }

        let stopped = false;
        let timer: ReturnType<typeof setTimeout>;
        let controller: AbortController | null = null;
        const poll = async () => {
            controller = new AbortController();

            try {
                const response = await fetch(
                    detailUrl(endpoints.detail, activeDetailId),
                    {
                        headers: { Accept: 'application/json' },
                        credentials: 'same-origin',
                        cache: 'no-store',
                        signal: controller.signal,
                    },
                );
                const updated = await readJson<Detail>(response);

                if (!stopped) {
                    setDetail(updated);
                    setHistory((items) =>
                        items.map((item) =>
                            item.id === updated.id
                                ? { ...item, status: updated.status }
                                : item,
                        ),
                    );
                }
            } catch {
                // The next poll retries transient network failures without overlapping requests.
            }

            if (!stopped) {
                timer = setTimeout(poll, 2500);
            }
        };
        timer = setTimeout(poll, 1500);

        return () => {
            stopped = true;
            clearTimeout(timer);
            controller?.abort();
        };
    }, [activeDetailId, activeDetailStatus, endpoints.detail]);

    const openQuestion = (id: string) => {
        setDetail(null);
        const savedQuestion = history.find((item) => item.id === id);
        const savedRevision = revisions.find(
            (item) => item.identifier === savedQuestion?.revision,
        );

        if (savedRevision) {
            setRevisionId(String(savedRevision.id));
        }

        const url = new URL(window.location.href);
        url.searchParams.set('question', id);
        window.history.replaceState(window.history.state, '', url);
        void loadDetail(id);
    };

    const submit = async (retry = false) => {
        if (submitting || viewedRevision?.ask_available === false) {
            return;
        }

        setError('');
        setQuestionError('');
        setFieldErrors({});
        let payload = payloadRef.current;

        if (!retry || !payload || !keyRef.current) {
            if (!revisionId) {
                setError(t('ask.choose_revision'));

                return;
            }

            if (!question.trim()) {
                setQuestionError(t('ask.question_required'));

                return;
            }

            payload = buildAskPayload(
                draft,
                project.id,
                configuration.consent_version,
                consent,
            );

            if (!payload) {
                setError(t('ask.groq_errors.consent_required'));

                return;
            }

            payloadRef.current = payload;
            keyRef.current = crypto.randomUUID();
        }

        setSubmitting(true);
        setRetryAvailable(false);

        try {
            const token = document.querySelector<HTMLMetaElement>(
                'meta[name="csrf-token"]',
            )?.content;
            const response = await fetch(endpoints.store, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    ...(token ? { 'X-CSRF-TOKEN': token } : {}),
                },
                body: JSON.stringify({
                    ...payload,
                    idempotency_key: keyRef.current,
                }),
            });
            const accepted = await readJson<HistoryQuestion>(response);

            if (response.status !== 202) {
                throw new Error(t('ask.unexpected_response'));
            }

            keyRef.current = null;
            payloadRef.current = null;
            setQuestion('');
            setConsent(null);
            setDetail(null);
            const url = new URL(window.location.href);
            url.searchParams.set('question', accepted.id);
            window.history.replaceState(window.history.state, '', url);
            setHistory((items) => [
                accepted,
                ...items.filter((item) => item.id !== accepted.id),
            ]);
            await loadDetail(accepted.id);
        } catch (cause) {
            const failure = cause as Error & {
                status?: number;
                errors?: Record<string, string[]>;
            };

            if (
                failure.status &&
                failure.status >= 400 &&
                failure.status < 500
            ) {
                keyRef.current = null;
                payloadRef.current = null;
                setRetryAvailable(false);
                setFieldErrors(failure.errors ?? {});

                if (
                    failure.errors?.retrieval_method?.[0] &&
                    advancedSettingsRef.current
                ) {
                    advancedSettingsRef.current.open = true;
                }

                if (failure.errors?.question?.[0]) {
                    setQuestionError(failure.errors.question[0]);
                }

                const hasVisibleFieldError = [
                    'revision_id',
                    'question',
                    'model',
                    'provider',
                    'external_consent',
                    'retrieval_method',
                ].some((field) => Boolean(failure.errors?.[field]?.[0]));

                if (!hasVisibleFieldError) {
                    setError(failure.message || t('ask.error'));
                }
            } else {
                setError(failure.message || t('ask.error'));
                setRetryAvailable(
                    Boolean(keyRef.current && payloadRef.current),
                );
            }
        } finally {
            if (mountedRef.current) {
                setSubmitting(false);
            }
        }
    };

    const selectedModel = configuration.models.find(
        (item) => item.id === model,
    );
    const statusLabel = (status: Status) => t(`ask.status.${status}`);
    const seconds =
        detail?.metrics.inference_duration_ns == null
            ? null
            : (detail.metrics.inference_duration_ns / 1e9).toFixed(2);

    return (
        <>
            <Head title={`${t('ask.title')} · ${project.name}`} />
            <main className="flex min-w-0 flex-1 flex-col gap-6 p-4 md:p-6">
                <header className="flex min-w-0 flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0 space-y-2">
                        <h1 className="text-2xl font-semibold tracking-tight break-words">
                            {t('ask.title')}
                        </h1>
                        <p className="max-w-3xl text-sm text-muted-foreground">
                            {t('ask.description', { project: project.name })}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {t('ask.help')}
                        </p>
                    </div>
                    <Button variant="outline" asChild>
                        <Link
                            href={
                                viewedRevision?.analysis_url ??
                                `/projects/${project.id}`
                            }
                        >
                            {t('ask.back_to_project')}
                        </Link>
                    </Button>
                </header>
                {viewedRevision && (
                    <p className="rounded-md border p-3 text-sm break-all">
                        {t('projects.revisions.ask_context')} #
                        {viewedRevision.id} ·{' '}
                        <code>{viewedRevision.identifier}</code>
                    </p>
                )}
                {error && (
                    <div
                        role="alert"
                        className="rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm break-words"
                    >
                        {error}
                    </div>
                )}
                <div className="grid min-w-0 gap-6 xl:grid-cols-[minmax(18rem,0.8fr)_minmax(0,1.6fr)]">
                    <div className="min-w-0 space-y-6">
                        <Card>
                            <CardHeader>
                                <CardTitle>{t('ask.new_question')}</CardTitle>
                            </CardHeader>
                            <CardContent className="space-y-4">
                                {viewedRevision?.ask_available === false ? (
                                    <p>
                                        {t(
                                            'projects.revisions.ask_unavailable',
                                        )}
                                    </p>
                                ) : revisions.length === 0 &&
                                  !loadingHistory ? (
                                    <div className="space-y-3 rounded-md border p-4 text-sm">
                                        <p>{t('ask.no_revisions')}</p>
                                        <Button variant="outline" asChild>
                                            <Link
                                                href={`/projects/${project.id}`}
                                            >
                                                {t('ask.open_indexing')}
                                            </Link>
                                        </Button>
                                    </div>
                                ) : (
                                    <>
                                        <div className="space-y-2">
                                            <Label htmlFor="revision">
                                                {t('ask.revision')}
                                            </Label>
                                            <select
                                                id="revision"
                                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm ring-offset-background outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                                value={revisionId}
                                                onChange={(event) => {
                                                    setConsent(null);
                                                    setRevisionId(
                                                        event.target.value,
                                                    );

                                                    setFieldErrors(
                                                        (errors) => ({
                                                            ...errors,
                                                            revision_id: [],
                                                        }),
                                                    );
                                                }}
                                                disabled={
                                                    !!viewedRevision ||
                                                    submitting ||
                                                    retryAvailable
                                                }
                                            >
                                                <option value="">
                                                    {t('ask.select_revision')}
                                                </option>
                                                {revisions.map((revision) => (
                                                    <option
                                                        key={revision.id}
                                                        value={revision.id}
                                                    >
                                                        {revision.identifier}
                                                    </option>
                                                ))}
                                            </select>
                                            <InputError
                                                message={
                                                    fieldErrors.revision_id?.[0]
                                                }
                                            />
                                            {revisionId && (
                                                <p className="font-mono text-xs break-all text-muted-foreground">
                                                    {t('ask.fingerprint')}:{' '}
                                                    {
                                                        revisions.find(
                                                            (item) =>
                                                                String(
                                                                    item.id,
                                                                ) ===
                                                                revisionId,
                                                        )?.fingerprint
                                                    }
                                                </p>
                                            )}
                                        </div>
                                        <div className="space-y-2">
                                            <Label htmlFor="provider">
                                                {t('ask.provider')}
                                            </Label>
                                            <select
                                                id="provider"
                                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                value={provider}
                                                disabled={
                                                    submitting || retryAvailable
                                                }
                                                onChange={(event) => {
                                                    const next =
                                                        event.target.value ===
                                                        'groq'
                                                            ? 'groq'
                                                            : 'ollama';
                                                    setProvider(next);
                                                    setModel(
                                                        firstProviderModel(
                                                            configuration.models,
                                                            next,
                                                            configuration.default_model,
                                                        ),
                                                    );
                                                    setConsent(null);
                                                    setFieldErrors({});
                                                }}
                                            >
                                                <option value="ollama">
                                                    {t('ask.provider_ollama')}
                                                </option>
                                                <option
                                                    value="groq"
                                                    disabled={
                                                        !configuration.groq_available
                                                    }
                                                >
                                                    {t('ask.provider_groq')}
                                                    {!configuration.groq_available &&
                                                        ' · ' +
                                                            t(
                                                                'ask.groq_unavailable',
                                                            )}
                                                </option>
                                            </select>
                                            <InputError
                                                message={
                                                    fieldErrors.provider?.[0]
                                                }
                                            />
                                        </div>
                                        <div className="space-y-2">
                                            <Label htmlFor="model">
                                                {t('ask.model')}
                                            </Label>
                                            <select
                                                id="model"
                                                className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                value={model}
                                                onChange={(event) => {
                                                    setConsent(null);
                                                    setModel(
                                                        event.target.value,
                                                    );

                                                    setFieldErrors(
                                                        (errors) => ({
                                                            ...errors,
                                                            model: [],
                                                        }),
                                                    );
                                                }}
                                                disabled={
                                                    submitting || retryAvailable
                                                }
                                            >
                                                {configuration.models
                                                    .filter(
                                                        (item) =>
                                                            item.provider ===
                                                            provider,
                                                    )
                                                    .map((item) => (
                                                        <option
                                                            key={item.id}
                                                            value={item.id}
                                                            disabled={
                                                                !item.available
                                                            }
                                                        >
                                                            {item.name}
                                                            {item.preview &&
                                                                ' · ' +
                                                                    t(
                                                                        'ask.groq_preview',
                                                                    )}
                                                            {!item.available &&
                                                                ' · ' +
                                                                    t(
                                                                        'ask.groq_unavailable',
                                                                    )}
                                                        </option>
                                                    ))}
                                            </select>
                                            {selectedModel && (
                                                <p className="text-xs text-muted-foreground">
                                                    {t(
                                                        selectedModel.description_key,
                                                    )}
                                                </p>
                                            )}
                                            {selectedModel?.provider ===
                                                'groq' && (
                                                <dl className="grid grid-cols-[1fr_auto] gap-x-2 text-xs text-muted-foreground">
                                                    <dt>
                                                        {t(
                                                            'ask.groq_native_parameters',
                                                        )}
                                                    </dt>
                                                    <dd>
                                                        {selectedModel.parameter_count?.toLocaleString()}
                                                    </dd>
                                                    <dt>
                                                        {t(
                                                            'ask.groq_native_context',
                                                        )}
                                                    </dt>
                                                    <dd>
                                                        {selectedModel.native_context?.toLocaleString()}
                                                    </dd>
                                                    <dt>
                                                        {t(
                                                            'ask.groq_native_output',
                                                        )}
                                                    </dt>
                                                    <dd>
                                                        {selectedModel.native_output?.toLocaleString()}
                                                    </dd>
                                                    <dt>
                                                        {t(
                                                            'ask.groq_source_limit',
                                                        )}
                                                    </dt>
                                                    <dd>
                                                        {selectedModel.configured_limits.source_context_tokens.toLocaleString()}
                                                    </dd>
                                                    <dt>
                                                        {t(
                                                            'ask.groq_answer_limit',
                                                        )}
                                                    </dt>
                                                    <dd>
                                                        {selectedModel.configured_limits.max_output_tokens.toLocaleString()}
                                                    </dd>
                                                </dl>
                                            )}
                                            <InputError
                                                message={fieldErrors.model?.[0]}
                                            />
                                        </div>
                                        <details
                                            ref={advancedSettingsRef}
                                            className="rounded-md border p-3"
                                        >
                                            <summary className="cursor-pointer text-sm font-medium">
                                                {t('ask.advanced_settings')}
                                            </summary>
                                            <div className="mt-4 space-y-2">
                                                <Label htmlFor="method">
                                                    {t('ask.retrieval')}
                                                </Label>
                                                <select
                                                    id="method"
                                                    aria-invalid={Boolean(
                                                        fieldErrors
                                                            .retrieval_method?.[0],
                                                    )}
                                                    aria-describedby="retrieval-method-error"
                                                    className="h-9 w-full rounded-md border border-input bg-background px-3 text-sm"
                                                    value={method}
                                                    onChange={(event) => {
                                                        setConsent(null);
                                                        setMethod(
                                                            event.target.value,
                                                        );

                                                        setFieldErrors(
                                                            (errors) => ({
                                                                ...errors,
                                                                retrieval_method:
                                                                    [],
                                                            }),
                                                        );
                                                    }}
                                                    disabled={
                                                        submitting ||
                                                        retryAvailable
                                                    }
                                                >
                                                    {configuration.methods.map(
                                                        (item) => (
                                                            <option
                                                                key={item}
                                                                value={item}
                                                            >
                                                                {t(
                                                                    `ask.methods.${item}`,
                                                                )}
                                                            </option>
                                                        ),
                                                    )}
                                                </select>
                                                {method === 'keyword' && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {t(
                                                            'ask.keyword_version',
                                                            {
                                                                version: String(
                                                                    configuration.keyword_retrieval_version,
                                                                ),
                                                            },
                                                        )}
                                                    </p>
                                                )}
                                                <p className="text-xs text-muted-foreground">
                                                    {t('ask.chunking_profile', {
                                                        profile:
                                                            configuration.chunking_profile,
                                                    })}
                                                </p>
                                                <InputError
                                                    id="retrieval-method-error"
                                                    message={
                                                        fieldErrors
                                                            .retrieval_method?.[0]
                                                    }
                                                />
                                            </div>
                                        </details>
                                        <div className="space-y-2">
                                            <Label htmlFor="question">
                                                {t('ask.question')}
                                            </Label>
                                            <textarea
                                                id="question"
                                                className="min-h-32 w-full resize-y rounded-md border border-input bg-background px-3 py-2 text-sm outline-none placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring disabled:opacity-50"
                                                maxLength={4000}
                                                value={question}
                                                onChange={(event) => {
                                                    setConsent(null);
                                                    setQuestion(
                                                        event.target.value,
                                                    );
                                                    setQuestionError('');

                                                    setFieldErrors(
                                                        (errors) => ({
                                                            ...errors,
                                                            question: [],
                                                        }),
                                                    );
                                                }}
                                                disabled={
                                                    submitting || retryAvailable
                                                }
                                                placeholder={t(
                                                    'ask.question_placeholder',
                                                )}
                                            />
                                            {questionError && (
                                                <InputError
                                                    message={questionError}
                                                />
                                            )}
                                            <p className="text-right text-xs text-muted-foreground">
                                                {question.length}/4000
                                            </p>
                                        </div>
                                        {provider === 'groq' && (
                                            <div className="space-y-2 rounded-md border p-3 text-sm">
                                                <p
                                                    id="cloud-policy"
                                                    className="text-muted-foreground"
                                                >
                                                    {t('ask.groq_policy')}{' '}
                                                    <a
                                                        className="underline"
                                                        href="https://console.groq.com/docs/your-data"
                                                        target="_blank"
                                                        rel="noreferrer"
                                                    >
                                                        {t(
                                                            'ask.groq_policy_link',
                                                        )}
                                                    </a>
                                                </p>
                                                <label className="flex items-start gap-2">
                                                    <input
                                                        type="checkbox"
                                                        className="mt-1 size-4 shrink-0 accent-primary"
                                                        aria-describedby="cloud-policy"
                                                        checked={
                                                            consentScope !==
                                                                null &&
                                                            consent ===
                                                                consentScope
                                                        }
                                                        disabled={
                                                            submitting ||
                                                            retryAvailable
                                                        }
                                                        onChange={(event) => {
                                                            setConsent(
                                                                event.target
                                                                    .checked
                                                                    ? consentScope
                                                                    : null,
                                                            );
                                                            setFieldErrors(
                                                                (errors) => ({
                                                                    ...errors,
                                                                    external_consent:
                                                                        [],
                                                                }),
                                                            );
                                                        }}
                                                    />
                                                    {t('ask.groq_consent')}
                                                </label>
                                                <InputError
                                                    message={
                                                        fieldErrors
                                                            .external_consent?.[0]
                                                    }
                                                />
                                            </div>
                                        )}
                                        {retryAvailable ? (
                                            <div className="space-y-2">
                                                <p className="text-xs text-muted-foreground">
                                                    {t(
                                                        'ask.retry_same_submission',
                                                    )}
                                                </p>
                                                <Button
                                                    className="w-full"
                                                    onClick={() =>
                                                        void submit(true)
                                                    }
                                                    disabled={submitting}
                                                >
                                                    {submitting && <Spinner />}
                                                    {t('ask.retry')}
                                                </Button>
                                                <Button
                                                    variant="outline"
                                                    className="w-full"
                                                    onClick={() => {
                                                        keyRef.current = null;
                                                        payloadRef.current =
                                                            null;
                                                        setRetryAvailable(
                                                            false,
                                                        );
                                                        setError('');
                                                        setConsent(null);
                                                    }}
                                                >
                                                    {t('ask.start_new')}
                                                </Button>
                                            </div>
                                        ) : (
                                            <Button
                                                className="w-full"
                                                onClick={() => void submit()}
                                                disabled={
                                                    submitting ||
                                                    !revisions.length ||
                                                    (provider === 'groq' &&
                                                        (!configuration.groq_available ||
                                                            consentScope ===
                                                                null ||
                                                            consent !==
                                                                consentScope ||
                                                            !selectedModel?.available))
                                                }
                                            >
                                                {submitting && <Spinner />}
                                                {t('ask.submit')}
                                            </Button>
                                        )}
                                    </>
                                )}
                            </CardContent>
                        </Card>
                        <Card>
                            <CardHeader className="flex flex-row items-center justify-between gap-2">
                                <CardTitle>{t('ask.history')}</CardTitle>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => {
                                        setLoadingHistory(true);
                                        void loadHistory();
                                    }}
                                    disabled={loadingHistory}
                                >
                                    {loadingHistory && <Spinner />}
                                    {t('ask.refresh')}
                                </Button>
                            </CardHeader>
                            <CardContent className="space-y-2">
                                {loadingHistory && history.length === 0 ? (
                                    <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                        <Spinner />
                                        {t('ask.loading')}
                                    </div>
                                ) : history.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        {t('ask.empty_history')}
                                    </p>
                                ) : (
                                    history.map((item) => (
                                        <button
                                            type="button"
                                            key={item.id}
                                            onClick={() =>
                                                openQuestion(item.id)
                                            }
                                            className={`w-full min-w-0 rounded-md border p-3 text-left transition-colors hover:bg-accent ${detail?.id === item.id ? 'border-primary' : ''}`}
                                        >
                                            <span className="flex min-w-0 items-start justify-between gap-2">
                                                <span className="min-w-0 text-sm font-medium break-words">
                                                    {item.question}
                                                </span>
                                                <Badge
                                                    variant={
                                                        item.status ===
                                                        'completed'
                                                            ? 'default'
                                                            : 'secondary'
                                                    }
                                                    className="shrink-0"
                                                >
                                                    {statusLabel(item.status)}
                                                </Badge>
                                            </span>
                                            <span className="mt-1 block text-xs break-all text-muted-foreground">
                                                {item.revision}
                                            </span>
                                            <span className="block text-xs break-words text-muted-foreground">
                                                {t(
                                                    'ask.provider_' +
                                                        item.provider,
                                                )}{' '}
                                                · {item.model}
                                            </span>
                                        </button>
                                    ))
                                )}
                            </CardContent>
                        </Card>
                    </div>
                    <section className="min-w-0 space-y-6" aria-live="polite">
                        {!detail && !loadingDetail ? (
                            <Card>
                                <CardContent className="py-12 text-center text-sm text-muted-foreground">
                                    {t('ask.select_or_submit')}
                                </CardContent>
                            </Card>
                        ) : loadingDetail && !detail ? (
                            <Card>
                                <CardContent className="flex items-center justify-center gap-2 py-12 text-sm text-muted-foreground">
                                    <Spinner />
                                    {t('ask.loading_detail')}
                                </CardContent>
                            </Card>
                        ) : (
                            detail && (
                                <>
                                    <Card>
                                        <CardHeader>
                                            <div className="flex flex-wrap items-start justify-between gap-3">
                                                <CardTitle className="min-w-0 break-words">
                                                    {detail.question}
                                                </CardTitle>
                                                <Badge
                                                    variant={
                                                        detail.status ===
                                                        'completed'
                                                            ? 'default'
                                                            : detail.status ===
                                                                'failed'
                                                              ? 'destructive'
                                                              : 'secondary'
                                                    }
                                                >
                                                    {statusLabel(detail.status)}
                                                </Badge>
                                            </div>
                                        </CardHeader>
                                        <CardContent className="space-y-4">
                                            <dl className="grid min-w-0 gap-3 text-sm sm:grid-cols-2">
                                                <div className="min-w-0">
                                                    <dt className="text-muted-foreground">
                                                        {t('ask.revision')}
                                                    </dt>
                                                    <dd className="font-mono text-xs break-all">
                                                        {detail.revision}
                                                    </dd>
                                                </div>
                                                <div>
                                                    <dt className="text-muted-foreground">
                                                        {t('ask.model')}
                                                    </dt>
                                                    <dd className="font-mono text-xs break-all">
                                                        {detail.model}
                                                    </dd>
                                                </div>
                                                <div>
                                                    <dt className="text-muted-foreground">
                                                        {t('ask.provider')}
                                                    </dt>
                                                    <dd>
                                                        {t(
                                                            'ask.provider_' +
                                                                detail.provider,
                                                        )}
                                                    </dd>
                                                </div>
                                                {detail.returned_model &&
                                                    detail.returned_model !==
                                                        detail.model && (
                                                        <div>
                                                            <dt className="text-muted-foreground">
                                                                {t(
                                                                    'ask.groq_assumed_provider',
                                                                )}
                                                            </dt>
                                                            <dd className="font-mono text-xs break-all">
                                                                {
                                                                    detail.returned_model
                                                                }
                                                            </dd>
                                                        </div>
                                                    )}
                                                <div>
                                                    <dt className="text-muted-foreground">
                                                        {t('ask.retrieval')}
                                                    </dt>
                                                    <dd>
                                                        {t(
                                                            `ask.methods.${detail.retrieval_method}`,
                                                        )}
                                                        <span className="block text-xs text-muted-foreground">
                                                            {t(
                                                                'ask.chunking_profile',
                                                                {
                                                                    profile:
                                                                        detail.chunking_profile,
                                                                },
                                                            )}
                                                        </span>
                                                        {detail.retrieval_method ===
                                                            'smart' && (
                                                            <span className="block text-xs text-muted-foreground">
                                                                {t(
                                                                    'ask.smart_version',
                                                                    {
                                                                        version:
                                                                            String(
                                                                                detail.retrieval_version,
                                                                            ),
                                                                    },
                                                                )}
                                                            </span>
                                                        )}
                                                        {detail.retrieval_method ===
                                                            'keyword' && (
                                                            <span className="block text-xs text-muted-foreground">
                                                                {t(
                                                                    'ask.keyword_version',
                                                                    {
                                                                        version:
                                                                            String(
                                                                                detail.retrieval_version,
                                                                            ),
                                                                    },
                                                                )}
                                                            </span>
                                                        )}
                                                    </dd>
                                                </div>
                                                <div>
                                                    <dt className="text-muted-foreground">
                                                        {t('ask.created')}
                                                    </dt>
                                                    <dd>
                                                        {detail.created_at
                                                            ? new Date(
                                                                  detail.created_at,
                                                              ).toLocaleString()
                                                            : '—'}
                                                    </dd>
                                                </div>
                                            </dl>
                                            {detail.status === 'queued' ||
                                            detail.status === 'preparing' ||
                                            detail.status === 'running' ? (
                                                <p className="flex items-center gap-2 rounded-md bg-muted p-3 text-sm">
                                                    <Spinner />
                                                    {t(
                                                        `ask.status_help.${detail.status}`,
                                                    )}
                                                </p>
                                            ) : null}
                                            {detail.safe_error && (
                                                <p
                                                    role="alert"
                                                    className="rounded-md border border-destructive/40 p-3 text-sm break-words"
                                                >
                                                    {detail.safe_error}
                                                </p>
                                            )}
                                            {detail.retrieval_evidence && (
                                                <div className="space-y-2 rounded-md border p-3 text-sm">
                                                    <p>
                                                        {t(
                                                            `ask.evidence.${detail.retrieval_evidence.status}`,
                                                        )}
                                                    </p>
                                                    {detail.retrieval_evidence
                                                        .alternatives.length >
                                                        0 && (
                                                        <p>
                                                            {t(
                                                                'ask.evidence_alternatives',
                                                                {
                                                                    entities:
                                                                        detail.retrieval_evidence.alternatives.join(
                                                                            ', ',
                                                                        ),
                                                                },
                                                            )}
                                                        </p>
                                                    )}
                                                    {detail.retrieval_evidence
                                                        .missing.length > 0 && (
                                                        <p className="text-muted-foreground">
                                                            {t(
                                                                'ask.evidence_missing',
                                                                {
                                                                    categories:
                                                                        detail.retrieval_evidence.missing
                                                                            .map(
                                                                                (
                                                                                    category,
                                                                                ) =>
                                                                                    t(
                                                                                        `ask.evidence_categories.${category}`,
                                                                                    ),
                                                                            )
                                                                            .join(
                                                                                ', ',
                                                                            ),
                                                                },
                                                            )}
                                                        </p>
                                                    )}
                                                </div>
                                            )}
                                            {detail.answer && (
                                                <div className="space-y-2">
                                                    <h2 className="font-medium">
                                                        {t('ask.answer')}
                                                    </h2>
                                                    <pre className="max-h-[32rem] overflow-auto rounded-md border bg-muted/40 p-4 font-sans text-sm leading-relaxed break-words whitespace-pre-wrap">
                                                        {detail.answer}
                                                    </pre>
                                                    {detail.status ===
                                                        'incomplete' &&
                                                        detail.completion
                                                            .stop_reason && (
                                                            <p className="text-xs text-muted-foreground">
                                                                {t(
                                                                    'ask.stop_reason',
                                                                )}
                                                                :{' '}
                                                                {
                                                                    detail
                                                                        .completion
                                                                        .stop_reason
                                                                }
                                                            </p>
                                                        )}
                                                </div>
                                            )}
                                        </CardContent>
                                    </Card>
                                    <Card>
                                        <CardHeader>
                                            <CardTitle>
                                                {t('ask.sources')}
                                            </CardTitle>
                                            <p className="text-sm text-muted-foreground">
                                                {t(
                                                    detail.retrieval_evidence &&
                                                        detail
                                                            .retrieval_evidence
                                                            .status !==
                                                            'sufficient'
                                                        ? 'ask.evidence_sources_help'
                                                        : 'ask.sources_help',
                                                )}
                                            </p>
                                        </CardHeader>
                                        <CardContent className="space-y-4">
                                            {detail.sources.length === 0 ? (
                                                <p className="text-sm text-muted-foreground">
                                                    {t('ask.no_sources')}
                                                </p>
                                            ) : (
                                                detail.sources.map(
                                                    (source, index) => (
                                                        <div
                                                            key={`${source.source}-${index}`}
                                                            className="min-w-0 overflow-hidden rounded-md border"
                                                        >
                                                            <h3 className="border-b bg-muted/50 px-3 py-2 font-mono text-xs break-all">
                                                                {source.source}
                                                            </h3>
                                                            <pre className="max-h-96 overflow-auto p-3 font-mono text-xs leading-5">
                                                                <code>
                                                                    {
                                                                        source.content
                                                                    }
                                                                </code>
                                                            </pre>
                                                        </div>
                                                    ),
                                                )
                                            )}
                                        </CardContent>
                                    </Card>
                                    <Card>
                                        <CardHeader>
                                            <CardTitle>
                                                {t('ask.metrics')}
                                            </CardTitle>
                                        </CardHeader>
                                        <CardContent>
                                            <dl className="grid min-w-0 gap-4 text-sm sm:grid-cols-2 lg:grid-cols-3">
                                                {[
                                                    [
                                                        t('ask.input_tokens'),
                                                        detail.metrics
                                                            .actual_input_tokens,
                                                    ],
                                                    [
                                                        t('ask.output_tokens'),
                                                        detail.metrics
                                                            .actual_output_tokens,
                                                    ],
                                                    [
                                                        t(
                                                            'ask.groq_total_tokens',
                                                        ),
                                                        detail.metrics
                                                            .actual_total_tokens,
                                                    ],
                                                    [
                                                        t(
                                                            'ask.inference_duration',
                                                        ),
                                                        seconds == null
                                                            ? null
                                                            : `${seconds} s`,
                                                    ],
                                                    [
                                                        t('ask.wall_time'),
                                                        detail.metrics
                                                            .inference_wall_ms ==
                                                        null
                                                            ? null
                                                            : `${detail.metrics.inference_wall_ms} ms`,
                                                    ],
                                                    [
                                                        t(
                                                            'ask.estimated_tokens',
                                                        ),
                                                        detail.metrics
                                                            .estimated_prompt_tokens,
                                                    ],
                                                ].map(([label, value]) => (
                                                    <div
                                                        key={String(label)}
                                                        className="min-w-0 rounded-md border p-3"
                                                    >
                                                        <dt className="text-xs text-muted-foreground">
                                                            {label}
                                                        </dt>
                                                        <dd className="mt-1 font-mono break-words">
                                                            {value ?? '—'}
                                                        </dd>
                                                    </div>
                                                ))}
                                            </dl>
                                        </CardContent>
                                    </Card>
                                </>
                            )
                        )}
                    </section>
                </div>
            </main>
        </>
    );
}
