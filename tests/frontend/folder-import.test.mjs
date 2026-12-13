import assert from 'node:assert/strict';
import test from 'node:test';
import {
    ImportError,
    nextBatch,
    prepareFolder,
    transfer,
} from '../../resources/js/lib/folder-import.ts';

const options = {
    base: '/projects/1/uploads',
    limits: {
        files: 4,
        bytes: 8,
        fileBytes: 4,
        entries: 8,
        batchFiles: 2,
        batchBytes: 3,
    },
    exclusions: {
        directories: ['vendor', '.git'],
        cache: 'bootstrap/cache',
        env: '.env',
        extensions: ['key', 'pem'],
    },
};
function file(path, data = 'a') {
    const f = new File([data], path.split('/').at(-1));
    Object.defineProperty(f, 'webkitRelativePath', { value: path });

    return f;
}
test('selection removes one outer prefix, skips excluded files before reads, and sorts slots', async () => {
    const excluded = file('sample/vendor/key.php');
    excluded.arrayBuffer = () => assert.fail('excluded file was read');
    const chosen = [
        file('sample/z'),
        excluded,
        file('sample/sample/a'),
        file('sample/binary', new Uint8Array([0])),
        file('sample/utf8', new Uint8Array([255])),
    ];
    const p = await prepareFolder(chosen, options);
    assert.deepEqual(
        p.manifest.map((e) => e.path),
        ['sample/a', 'z'],
    );
    assert.equal(p.files[0], chosen[2]);
    assert.equal(p.bytes, 2);
    assert.deepEqual(
        p.skipped.map((s) => s.reason),
        ['excluded', 'binary', 'binary'],
    );
    assert.equal(
        p.signature,
        (await prepareFolder(chosen.reverse(), options)).signature,
    );
});
test('invalid roots, collisions, unreadable files and effective limits are rejected', async () => {
    for (const paths of [
        ['a/x', 'b/y'],
        ['root/../abc'],
        ['root/A/x', 'root/a/y'],
        ['root/a', 'root/a/b'],
        ['root/AUX.txt'],
        ['root/a.'],
        ['root/'],
    ]) {
        await assert.rejects(
            prepareFolder(
                paths.map((p) => file(p)),
                options,
            ),
            ImportError,
        );
    }

    for (const limits of [
        { files: 1 },
        { bytes: 1 },
        { fileBytes: 0 },
        { entries: 2 },
    ]) {
        await assert.rejects(
            prepareFolder([file('r/a'), file('r/b/c')], {
                ...options,
                limits: { ...options.limits, ...limits },
            }),
            /limit/,
        );
    }

    const f = file('root/a');
    f.arrayBuffer = async () => {
        throw Error();
    };
    await assert.rejects(prepareFolder([f], options), /unreadable/);
});
test('batch boundaries include both count and bytes', () => {
    const manifest = [1, 1, 1, 3, 2].map((size) => ({ size }));
    assert.deepEqual(nextBatch(manifest, [], options.limits), [0, 1]);
    assert.deepEqual(nextBatch(manifest, [0, 1], options.limits), [2]);
    assert.deepEqual(nextBatch(manifest, [0, 1, 2], options.limits), [3]);
});
test('retry reconciles lost creation, batch and publication acknowledgements', async () => {
    const preview = await prepareFolder([file('r/a')], options);
    let session = { key: 'fixed', signature: preview.signature },
        creates = 0,
        batches = 0,
        publishes = 0;
    const state = {
        id: 1,
        received: [],
        folder: 'r',
        manifest: preview.manifest,
        state: 'open',
    };
    const call = async (url, method, body) => {
        if (url === options.base) {
            assert.equal(JSON.parse(body).request_key, 'fixed');

            if (++creates === 1) {
                throw Error('network');
            }
        } else if (url.endsWith('/files')) {
            batches++;
            assert.deepEqual([...body.keys()], ['files[0]']);
            state.received = [0];

            throw Error('network');
        } else if (url.endsWith('/complete')) {
            state.state = 'ready';
        } else if (url.endsWith('/publish')) {
            Object.assign(state, {
                state: 'published',
                project_source_id: 2,
                project_revision_id: 3,
                index_run_id: 4,
            });

            if (++publishes === 1) {
                throw new ImportError('503');
            }
        } else {
            assert.equal(method, 'GET');
        }

        return structuredClone(state);
    };
    const send = (p = preview) =>
        transfer(
            options,
            p,
            session,
            (r) => {
                session = r;
            },
            () => {},
            false,
            call,
        );
    await assert.rejects(send(), /network/);
    await assert.rejects(send(), /network/);
    await assert.rejects(
        send(await prepareFolder([file('r/a', 'b')], options)),
        /mismatch/,
    );
    await assert.rejects(send(), /503/);
    assert.equal(await send(), 'published');
    assert.deepEqual([creates, batches, publishes], [2, 1, 2]);
});
test('cancel reconciles a concurrent publish and rejects malformed progress', async () => {
    const p = await prepareFolder([file('r/a')], options),
        session = { key: 'key', signature: p.signature, id: 1 };
    let gets = 0;
    const run = (call) =>
        transfer(
            options,
            p,
            session,
            () => {},
            () => {},
            true,
            call,
        );
    assert.equal(
        await run(async (url, method) => {
            if (method === 'DELETE') {
                throw new ImportError('409');
            }

            return {
                id: 1,
                folder: 'r',
                manifest: p.manifest,
                received: [0],
                state: ++gets === 1 ? 'ready' : 'published',
                project_source_id: 1,
                project_revision_id: 2,
                index_run_id: 3,
            };
        }),
        'published',
    );
    await assert.rejects(
        run(async () => ({ state: 'open', received: [999] })),
        /response/,
    );
    await assert.rejects(
        run(async () => {
            throw new ImportError('network');
        }),
        /network/,
    );
});
