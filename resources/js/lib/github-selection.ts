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
