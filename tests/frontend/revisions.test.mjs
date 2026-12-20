import assert from 'node:assert/strict';
import test from 'node:test';
import {
    isImportedCommit,
    revisionStatus,
    shortSha,
} from '../../resources/js/lib/revisions.ts';

test('an unsuccessful latest attempt does not erase a completed analysis', () => {
    assert.equal(revisionStatus('failed', true), 'completed');
    assert.equal(revisionStatus('failed', false), 'failed');
    assert.equal(revisionStatus('pending', true), 'pending');
    assert.equal(revisionStatus('running', false), 'running');
    assert.equal(revisionStatus(null, false), 'not_started');
});

test('the imported commit must match both the full SHA and the branch', () => {
    const sha = 'abcdef123456abcdef123456abcdef123456abcd';
    const commit = { sha, branch: 'release/v2' };
    assert.equal(shortSha(sha), 'abcdef123456');
    assert.equal(isImportedCommit(commit, sha, 'release/v2'), true);
    assert.equal(isImportedCommit(commit, sha, 'main'), false);
    assert.equal(isImportedCommit(commit, null, null), false);
    assert.equal(isImportedCommit(commit, shortSha(sha), 'release/v2'), false);
});
