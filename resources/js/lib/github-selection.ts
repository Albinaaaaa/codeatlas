export type Repository = {
    id: number;
    owner: string;
    name: string;
    full_name: string;
    visibility: 'public' | 'private' | 'internal';
    default_branch: string | null;
};

export function searchRepositories(repositories: Repository[], query: string) {
    const term = query.trim().toLowerCase();

    return repositories.filter((repo) =>
        repo.full_name.toLowerCase().includes(term),
    );
}

export function defaultBranch(branches: string[], preferred: string | null) {
    return preferred && branches.includes(preferred) ? preferred : '';
}

export function importErrorKey(code: string) {
    switch (code) {
        case '413':
            return 'import_limit';
        case '422':
            return 'invalid_archive';
        case '504':
            return 'timeout';
        case '409':
            return 'busy';
        default:
            return null;
    }
}

export function syncError(code: string) {
    switch (code) {
        case '410':
        case '419':
            return 'expired';
        case '404':
            return 'missing';
        case '429':
        case '403':
            return 'limited';
        case '409':
            return 'sync_conflict';
        default:
            return importErrorKey(code) ?? 'api_error';
    }
}
