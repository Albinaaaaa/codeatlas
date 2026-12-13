export type RepositoryScanStatus =
    'pending' | 'running' | 'completed' | 'failed';

export type RepositoryScanSummary = {
    status: RepositoryScanStatus;
    revision: string;
    files_count: number;
    issues_count: number;
    completed_at: string | null;
    failure_reason: string | null;
    steps: Array<{
        name: string;
        status: RepositoryScanStatus;
        records_processed: number;
        metadata: Record<string, unknown>;
        failure_reason: string | null;
    }>;
};

export type LocalProjectSourceSummary = {
    id: number;
    type: 'local_directory';
    display_path: string | null;
    status: 'available' | 'unavailable';
    scan: RepositoryScanSummary | null;
};

export type ProjectSourceEndpoints = {
    directories: string;
    local: string;
    scan: string;
};

export type UploadedSource = {
    type: 'uploaded_directory';
    id: number;
    folder: string;
    revision_id: number;
    run_id: number;
    scan: RepositoryScanSummary;
};
