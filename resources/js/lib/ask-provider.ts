export type AskProvider = 'ollama' | 'groq';

export type AskDraft = {
    provider: AskProvider;
    revision_id: number;
    question: string;
    model: string;
    retrieval_method: string;
};

export type AskPayload = AskDraft & {
    external_consent?: true;
    consent_version?: string;
};

export function firstProviderModel(
    models: { id: string; provider: AskProvider; available: boolean }[],
    provider: AskProvider,
    preferred?: string,
): string {
    const available = models.filter(
        (model) => model.provider === provider && model.available,
    );

    return (
        available.find((model) => model.id === preferred)?.id ??
        available[0]?.id ??
        ''
    );
}

export function buildAskPayload(
    draft: AskDraft,
    project: number,
    version: string | null,
    consent: string | null,
): AskPayload | null {
    if (draft.provider === 'ollama') {
        return draft;
    }

    if (
        version === null ||
        consent !== askConsentScope(draft, project, version)
    ) {
        return null;
    }

    return { ...draft, external_consent: true, consent_version: version };
}

export function askConsentScope(
    draft: AskDraft,
    project: number,
    version: string,
): string {
    return JSON.stringify([
        project,
        version,
        draft.provider,
        draft.revision_id,
        draft.model,
        draft.retrieval_method,
        draft.question,
    ]);
}
