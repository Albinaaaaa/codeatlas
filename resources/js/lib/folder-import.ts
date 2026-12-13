export type Limits = {
    files: number;
    bytes: number;
    fileBytes: number;
    entries: number;
    batchFiles: number;
    batchBytes: number;
};
export type Options = {
    base: string;
    disconnect: string;
    localConflict: boolean;
    limits: Limits;
    exclusions: {
        directories: string[];
        cache: string;
        env: string;
        extensions: string[];
    };
};
type Entry = { path: string; size: number; sha256: string };
export type Preview = {
    folder: string;
    manifest: Entry[];
    files: File[];
    bytes: number;
    skipped: { path: string; reason: 'excluded' | 'binary' }[];
    signature: string;
};
export type Recovery = { key: string; signature: string; id?: number };
export type Phase = 'open' | 'ready' | 'published';
type Progress = { id: number; state: Phase; received: number[] };

export class ImportError extends Error {
    code: string;
    detail: string;
    constructor(code: string, detail = '') {
        super(code);
        this.code = code;
        this.detail = detail;
    }
}

async function digest(bytes: ArrayBuffer) {
    const hash = await crypto.subtle.digest('SHA-256', bytes);

    return Array.from(new Uint8Array(hash), (b) =>
        b.toString(16).padStart(2, '0'),
    ).join('');
}

export async function prepareFolder(
    input: Iterable<File>,
    { limits, exclusions }: Pick<Options, 'limits' | 'exclusions'>,
): Promise<Preview> {
    if (!globalThis.crypto?.subtle || !crypto.randomUUID) {
        throw new ImportError('unsupported');
    }

    const included: { file: File; entry: Entry }[] = [];
    const skipped: Preview['skipped'] = [];
    const destinations = new Map<string, string | null>();
    let folder = '',
        bytes = 0;

    for (const file of input) {
        const parts = file.webkitRelativePath.split('/');
        const root = parts.shift();
        const path = parts.join('/');

        if (
            !root ||
            !path ||
            (folder && root !== folder) ||
            [...root].length > 128 ||
            root === '.' ||
            root === '..' ||
            /[\\:]/.test(root)
        ) {
            throw new ImportError('path', path);
        }

        folder = root;
        const lower = path.toLowerCase().split('/');
        const name = lower.at(-1)!;

        if (
            lower.some((p) => exclusions.directories.includes(p)) ||
            ('/' + lower.join('/') + '/').includes(
                '/' + exclusions.cache + '/',
            ) ||
            name === exclusions.env ||
            name.startsWith(exclusions.env + '.') ||
            exclusions.extensions.some((ext) => name.endsWith('.' + ext))
        ) {
            skipped.push({ path, reason: 'excluded' });
            continue;
        }

        if (
            path.length > 240 ||
            parts.some(
                (p) =>
                    !/^[a-z0-9._@+() -]+$/i.test(p) ||
                    p.trim() !== p ||
                    p.endsWith('.') ||
                    /^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\.|$)/i.test(p),
            )
        ) {
            throw new ImportError('path', path);
        }

        if (file.size > limits.fileBytes) {
            throw new ImportError('limit', path);
        }

        let buffer: ArrayBuffer;

        try {
            buffer = await file.arrayBuffer();
        } catch {
            throw new ImportError('unreadable', path);
        }

        let binary = new Uint8Array(
            buffer,
            0,
            Math.min(buffer.byteLength, 8192),
        ).includes(0);

        try {
            new TextDecoder('utf-8', { fatal: true }).decode(buffer);
        } catch {
            binary = true;
        }

        if (binary) {
            skipped.push({ path, reason: 'binary' });
            continue;
        }

        let prefix = '';

        for (const segment of parts) {
            prefix = prefix ? prefix + '/' + segment : segment;
            const key = prefix.toLowerCase();

            if (
                destinations.has(key) &&
                (prefix === path || destinations.get(key) !== prefix)
            ) {
                throw new ImportError('collision', path);
            }

            destinations.set(key, prefix === path ? null : prefix);
        }

        bytes += file.size;

        if (
            bytes > limits.bytes ||
            included.length >= limits.files ||
            destinations.size > limits.entries
        ) {
            throw new ImportError('limit', path);
        }

        included.push({
            file,
            entry: { path, size: file.size, sha256: await digest(buffer) },
        });
    }

    included.sort((a, b) =>
        a.entry.path < b.entry.path ? -1 : a.entry.path > b.entry.path ? 1 : 0,
    );
    const manifest = included.map((x) => x.entry);
    const signature = await digest(
        new TextEncoder().encode(JSON.stringify([folder, manifest])).buffer,
    );

    return {
        folder,
        bytes,
        skipped,
        manifest,
        files: included.map((x) => x.file),
        signature,
    };
}

export function nextBatch(
    manifest: Entry[],
    received: number[],
    limits: Limits,
) {
    const slots: number[] = [];
    let bytes = 0;

    for (const [i, entry] of manifest.entries()) {
        if (received.includes(i)) {
            continue;
        }

        if (
            slots.length === limits.batchFiles ||
            bytes + entry.size > limits.batchBytes
        ) {
            break;
        }

        bytes += entry.size;
        slots.push(i);
    }

    return slots;
}

export type Call = (
    url: string,
    method: string,
    body?: string | FormData,
) => Promise<unknown>;
export const request: Call = async (url, method, body) => {
    const token = document.querySelector<HTMLMetaElement>(
        'meta[name="csrf-token"]',
    )?.content;
    const xsrf = document.cookie
        .split('; ')
        .find((x) => x.startsWith('XSRF-TOKEN='))
        ?.slice(11);
    let response: Response;

    try {
        response = await fetch(url, {
            method,
            body,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                ...(xsrf
                    ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf) }
                    : { 'X-CSRF-TOKEN': token ?? '' }),
                ...(typeof body === 'string'
                    ? { 'Content-Type': 'application/json' }
                    : {}),
            },
        });
    } catch {
        throw new ImportError('network');
    }

    if (!response.ok) {
        const errors = await response.json().catch(() => null);

        throw new ImportError(
            String(response.status),
            typeof errors?.message === 'string' ? errors.message : '',
        );
    }

    if (response.status === 204) {
        return null;
    }

    try {
        return await response.json();
    } catch {
        throw new ImportError('response');
    }
};

function progress(value: unknown, preview: Preview, id?: number): Progress {
    if (!value || typeof value !== 'object') {
        throw new ImportError('response');
    }

    const p = value as Record<string, unknown>;

    if (
        typeof p.id !== 'number' ||
        !Number.isSafeInteger(p.id) ||
        p.id <= 0 ||
        (id !== undefined && id !== p.id) ||
        !['open', 'ready', 'published'].includes(String(p.state)) ||
        p.folder !== preview.folder ||
        !Array.isArray(p.manifest) ||
        p.manifest.length !== preview.manifest.length ||
        !p.manifest.every(
            (e, i) =>
                e?.path === preview.manifest[i].path &&
                e.size === preview.manifest[i].size &&
                e.sha256 === preview.manifest[i].sha256,
        ) ||
        !Array.isArray(p.received) ||
        new Set(p.received).size !== p.received.length ||
        !p.received.every(
            (i) => Number.isInteger(i) && i >= 0 && i < preview.files.length,
        ) ||
        (p.state !== 'open' && p.received.length !== preview.files.length) ||
        (p.state === 'published' &&
            !['project_source_id', 'project_revision_id', 'index_run_id'].every(
                (k) => Number.isSafeInteger(p[k]) && Number(p[k]) > 0,
            ))
    ) {
        throw new ImportError('response');
    }

    return { id: p.id, state: p.state as Phase, received: p.received };
}

export async function transfer(
    options: Options,
    preview: Preview,
    session: Recovery,
    save: (r: Recovery) => void,
    notify: (p: Progress) => void,
    cancel = false,
    call: Call = request,
    stop = () => false,
) {
    if (session.signature !== preview.signature) {
        throw new ImportError('mismatch');
    }

    const base = options.base;
    const payload = JSON.stringify({
        request_key: session.key,
        folder: preview.folder,
        manifest: preview.manifest,
    });
    let current: Progress;

    try {
        current = progress(
            session.id
                ? await call(base + '/' + session.id, 'GET')
                : await call(base, 'POST', payload),
            preview,
            session.id,
        );
    } catch (error) {
        if (
            cancel &&
            session.id &&
            error instanceof ImportError &&
            error.code === '410'
        ) {
            if ((await call(base + '/' + session.id, 'DELETE')) !== null) {
                throw new ImportError('response');
            }

            return 'cancelled';
        }

        throw error;
    }

    save({ ...session, id: current.id });
    notify(current);
    const url = base + '/' + current.id;

    if (cancel) {
        if (current.state === 'published') {
            return 'published';
        }

        try {
            if ((await call(url, 'DELETE')) !== null) {
                throw new ImportError('response');
            }
        } catch (error) {
            if (
                error instanceof ImportError &&
                error.code === '409' &&
                progress(await call(url, 'GET'), preview, current.id).state ===
                    'published'
            ) {
                return 'published';
            }

            throw error;
        }

        return 'cancelled';
    }

    while (current.state === 'open') {
        if (stop()) {
            throw new ImportError('paused');
        }

        const batch = nextBatch(
            preview.manifest,
            current.received,
            options.limits,
        );

        if (!batch.length) {
            current = progress(
                await call(url + '/complete', 'POST'),
                preview,
                current.id,
            );

            if (current.state === 'open') {
                throw new ImportError('response');
            }
        } else {
            const form = new FormData();
            batch.forEach((i) =>
                form.append('files[' + i + ']', preview.files[i], 'slot'),
            );
            const previous = current.received;
            current = progress(
                await call(url + '/files', 'POST', form),
                preview,
                current.id,
            );

            if (
                ![...previous, ...batch].every((i) =>
                    current.received.includes(i),
                )
            ) {
                throw new ImportError('response');
            }
        }

        notify(current);
    }

    // Replay publish even for a receipt: enqueueing may have failed after the commit.
    if (stop()) {
        throw new ImportError('paused');
    }

    current = progress(
        await call(url + '/publish', 'POST'),
        preview,
        current.id,
    );

    if (current.state !== 'published') {
        throw new ImportError('response');
    }

    notify(current);

    return 'published';
}
