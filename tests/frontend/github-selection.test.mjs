import assert from 'node:assert/strict';
import test from 'node:test';
import {
    defaultBranch,
    searchRepositories,
} from '../../resources/js/lib/github-selection.ts';

test('search covers the full installation across pages, independent of case', () => {
    const repos = Array.from({ length: 105 }, (_, id) => ({
        id,
        full_name: 'Team/Repo-' + id,
    }));
    assert.deepEqual(searchRepositories(repos, '  REpo-104 '), [repos[104]]);
    assert.deepEqual(searchRepositories(repos, 'team/Repo-103'), [repos[103]]);
    assert.equal(searchRepositories(repos, '').length, 105);
    assert.deepEqual(searchRepositories(repos, 'missing'), []);
});

test('only preselect an existing default, including custom and slash names', () => {
    for (const name of ['main', 'master', 'release/next']) {
        assert.equal(defaultBranch(['other', name], name), name);
    }

    assert.equal(defaultBranch([], 'main'), '');
    assert.equal(defaultBranch(['main'], 'deleted'), '');
    assert.equal(defaultBranch(['main'], null), '');
});
