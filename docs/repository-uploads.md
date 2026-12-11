# Repository directory upload API

These same-origin web endpoints require an authenticated, verified project owner. Send the session cookie, CSRF token on mutations and `Accept: application/json`. The base URL is `/projects/{project}/uploads`. Collection and item responses use the same progress object.

| Operation | Request | Success |
|---|---|---|
| Create | POST base with the JSON below | 201, or 200 on identical replay |
| Upload | POST `/{id}/files`, multipart fields such as `files[0]` and `files[3]` containing raw files | 200 with cumulative progress |
| Progress | GET `/{id}` | 200 |
| Complete | POST `/{id}/complete` | 200 after rereading and verifying every staged file |
| Cancel | DELETE `/{id}` | 204 after private staging and the session are removed |

Example creation body (one empty file):

```json
{"request_key":"d81194fa-c140-4130-a1fe-421e8ea42e30","folder":"Example","manifest":[{"path":"src/empty.txt","size":0,"sha256":"e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855"}]}
```

Progress includes numeric `id`, `folder`, ordered `manifest`, `state`, ISO timestamp `expires_at` and `received` (sorted zero-based manifest indices). Slots identify files across batches. The folder label (up to 128 characters) and multipart filenames never determine a storage path. Only server-assigned session and slot numbers name private staging files.

Paths start inside the selected directory. Strip its outer folder prefix before submitting the manifest. Use slash-separated ASCII segments composed of letters, digits, spaces, and `._@+()-`. Leading/trailing spaces, trailing dots, traversal, empty segments, Windows device names, case aliases, duplicate paths and file/directory conflicts are rejected. Maximum path length is 240 characters. Omit paths excluded by RepositoryFilePolicy before creating the session. An excluded entry rejects the whole manifest with 422.

Send 1–512 files, at most 512 KiB each and 16 MiB combined. A batch contains 1–8 slots and at most 768 KiB of file payload. There are at most four outstanding sessions per owner across projects (429 on overflow), including ready and expired sessions until removed. Staging checks actual byte lengths and SHA-256 hashes against the frozen manifest before accepting a batch.

Creation freezes the manifest in the supplied order. Replay the same project, UUID, label and ordered manifest after a lost response. A changed request with the same key returns 409. In an open session a matching batch can be replayed without increasing progress. Unknown slots, invalid digests, lengths or different bytes return 422. Resume from GET progress after interruption. Incomplete or damaged staging returns 409 on completion. After completion the session is ready, further uploads return 409, and repeating completion verifies the files again. Cancel and recreate a session with damaged accepted bytes.

Open and ready sessions expire 24 hours after creation. Expired items return 410 and can still be cancelled. Cancellation and pruning release the creation key and quota; subsequent item requests return 404. To reclaim expired sessions, periodically invoke `php artisan repository-uploads:prune` (up to 50 per invocation). Expiry is enforced even between cleanup runs. This stage creates no repository source, published revision or scan job.
