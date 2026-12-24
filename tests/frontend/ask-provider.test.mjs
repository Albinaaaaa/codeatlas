import assert from 'node:assert/strict';
import test from 'node:test';
import {
    askConsentScope,
    buildAskPayload,
    firstProviderModel,
} from '../../resources/js/lib/ask-provider.ts';

const draft = {
    revision_id: 12,
    model: 'openai/gpt-oss-20b',
    question: 'How is the order validated?',
    provider: 'groq',
    retrieval_method: 'keyword',
};

test('changing provider selects an available model for that provider', () => {
    const models = [
        { id: 'qwen2.5-coder:1.5b', provider: 'ollama', available: true },
        { id: 'qwen/qwen3.8-27b', provider: 'groq', available: false },
        { id: draft.model, provider: 'groq', available: true },
    ];
    assert.equal(firstProviderModel(models, 'groq', models[0].id), draft.model);
    assert.equal(
        firstProviderModel(models, 'ollama', draft.model),
        models[0].id,
    );
    assert.equal(firstProviderModel(models.slice(0, 2), 'groq'), '');
});

test('external consent only applies to the exact draft and policy', () => {
    const version = 'groq-external-processing-v1';
    const consent = askConsentScope(draft, 4, version);
    assert.equal(buildAskPayload(draft, 4, version, null), null);
    assert.deepEqual(buildAskPayload(draft, 4, version, consent), {
        ...draft,
        external_consent: true,
        consent_version: version,
    });
    assert.equal(
        buildAskPayload({ ...draft, revision_id: 13 }, 4, version, consent),
        null,
    );
    assert.equal(
        buildAskPayload(
            { ...draft, question: 'New question' },
            4,
            version,
            consent,
        ),
        null,
    );
    assert.equal(
        buildAskPayload(
            { ...draft, model: 'openai/gpt-oss-120b' },
            4,
            version,
            consent,
        ),
        null,
    );
    assert.equal(buildAskPayload(draft, 5, version, consent), null);
    assert.equal(buildAskPayload(draft, 4, 'updated-policy', consent), null);

    const local = { ...draft, provider: 'ollama', model: 'qwen2.5-coder:1.5b' };
    assert.deepEqual(buildAskPayload(local, 4, version, consent), local);
});
