# Repository directory upload API

The project page offers folder import even when the server local workspace is disabled.
For a project without an active source, Connect source opens one dialog with
Upload from this computer and Connect a server folder choices. The server choice
appears when the local workspace feature is enabled. Existing source panels
provide updates and explicit disconnection before switching source types.
The picker removes one outer folder prefix, filters policy exclusions before reading,
checks text content, and hashes one file at a time. The preview lists omitted binary
or non-UTF-8 files and requires confirmation before any upload request.

Recovery metadata in sessionStorage is scoped to the signed-in user and project.
It contains the request key, session ID and a manifest signature. Files must be
reselected and verified after refresh. File contents are never stored there.
Continue reconciles acknowledged slots and retries the same publication after a 503.
Pause waits for the current request. Cancel checks publication first and requires
server confirmation. Forget recovery clears this tab's metadata; unpublished
server staging remains subject to expiry.

Uploaded-source status polls the project prop every two seconds while indexing.
Analysis reloads on terminal status and uses the active revision, including when
previously imported contents are reimported. Page reopening never replays imports.
Run client regression tests with `npm run test:uploads` on Node 22 or later.

These same-origin web endpoints require an authenticated, verified project owner. Send the session cookie, CSRF token on mutations and `Accept: application/json`. The base URL is `/projects/{project}/uploads`. Collection and item responses use the same progress object.

| Operation | Request | Success |
|---|---|---|
| Create | POST base with the JSON below | 201, or 200 on identical replay |
| Upload | POST `/{id}/files`, multipart fields such as `files[0]` and `files[3]` containing raw files | 200 with cumulative progress |
| Progress | GET `/{id}` | 200 |
| Complete | POST `/{id}/complete` | 200 after rereading and verifying every staged file |
| Publish | POST `/{id}/publish` with no body | 200 with the published receipt |
| Cancel | DELETE `/{id}` | 204 after private staging and the session are removed |

Example creation body (one empty file):

```json
{"request_key":"d81194fa-c140-4130-a1fe-421e8ea42e30","folder":"Example","manifest":[{"path":"src/empty.txt","size":0,"sha256":"e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"}]}
```

Progress includes numeric `id`, `folder`, ordered `manifest`, `state`, ISO timestamp `expires_at` and `received` (sorted zero-based manifest indices). Slots identify files across batches. The folder label (up to 128 characters) and multipart filenames never determine a storage path. Only server-assigned session and slot numbers name private staging files.

Paths start inside the selected directory. Strip its outer folder prefix before submitting the manifest. Use slash-separated ASCII segments composed of letters, digits, spaces, and `._@+()-`. Leading/trailing spaces, trailing dots, traversal, empty segments, Windows device names, case aliases, duplicate paths and file/directory conflicts are rejected. Maximum path length is 240 characters. Omit paths excluded by RepositoryFilePolicy before creating the session. An excluded entry rejects the whole manifest with 422.

Send 1–512 files, at most 512 KiB each and 16 MiB combined. A batch contains 1–8 slots and at most 768 KiB of file payload. There are at most four outstanding sessions per owner across projects (429 on overflow), including ready and expired sessions until removed. Staging checks actual byte lengths and SHA-256 hashes against the frozen manifest before accepting a batch.

Creation freezes the manifest in the supplied order. Replay the same project, UUID, label and ordered manifest after a lost response. A changed request with the same key returns 409. In an open session a matching batch can be replayed without increasing progress. Unknown slots, invalid digests, lengths or different bytes return 422. Resume from GET progress after interruption. Incomplete or damaged staging returns 409 on completion. After completion the session is ready, further uploads return 409, and repeating completion verifies the files again. Cancel and recreate a session with damaged accepted bytes.

Open and ready sessions expire 24 hours after creation. Expired unpublished items return 410 and can still be cancelled. Cancellation and pruning release the creation key and quota; subsequent item requests return 404. To reclaim expired sessions, periodically invoke `php artisan repository-uploads:prune` (up to 50 per invocation).

### Publication

Only an unexpired ready session can transition to published. A conflicting active local source or incomplete session returns 409. Publication checks every staged slot, revalidates the manifest and applies the project's snapshot limits. A binary, skipped or oversized file fails the whole import (422). Changed or missing staged bytes fail verification (409).

The published progress object includes numeric `project_source_id`, `project_revision_id` and `index_run_id`. The source is stable per project. Identical contents reuse its immutable revision, regardless of file order or folder label. Each newly published session gets its own indexing run. Publication records the originating upload ID and display label on a new revision.

The session, source activation, revision and run commit together. After commit the server removes slot files and queues indexing on the captured revision. If enqueueing fails (503), retry the same publish request. A replay returns the original receipt, even after expiry, another import or disconnection. It never switches the active source or creates another run. The first stage claims its run once, including when a queue acknowledgement is lost.

Published receipts retain the creation key and remain available through GET. They consume no outstanding-upload quota. File submission, completion and cancellation of a published session return 409. The expiry command skips published receipts. To disconnect the active uploaded source, send `DELETE /projects/{project}/sources/uploaded` (204). The source history, snapshots, indexing and saved answers remain available. Disconnect the active source explicitly before switching between upload and local directory.
