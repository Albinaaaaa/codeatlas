export type IndexingStatus = 'pending' | 'running' | 'completed' | 'failed';

export function revisionStatus(
    latest: IndexingStatus | null,
    hasAnalysis: boolean,
) {
    if (hasAnalysis && latest === 'failed') {
        return 'completed';
    }

    return latest ?? 'not_started';
}

export function shortSha(sha: string) {
    return sha.slice(0, 12);
}

export function isImportedCommit(
    commit: { sha: string; branch: string },
    sha: string | null,
    branch: string | null,
) {
    return commit.sha === sha && commit.branch === branch;
}
