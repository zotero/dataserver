# Zotero semantic architecture

## Architecture map

```text
   Mobile/Web/MCP                                                              Dataserver                                                                    semantic-processor                                                            Elasticsearch
┌──────────────────┐                                                  ┌─── Search & indexing ────┐                                                  ┌─────── Search & indexing ────────┐                                        ┌─────────────────────────────────┐
│  Online search  ╶┼──────── POST <userOrGroupPrefix>/search ────────▶│     Get, filter hits    ╶┼──────── POST /search (via load balancer) ───────▶│ Embed query                     ╶┼──────── Keyword + vector query ───────▶│  semantic-items-m{modelVersion} │
│                  │                                                  │                         ╶┼───── SQS indexing & cleanup (by libraryID) ─────▶│ Index library                    │   ┌──── Index ────────────────────────▶│ semantic-chunks-m{modelVersion} │
│                  │                                                  │    Track ES progress     │◀─ POST /embeddings/libraries/{libraryID}/index ──┼╴↻ Confirm page, fetch next       │   │                                    └─────────────────────────────────┘
│                  │                                                  │                          │                                                  │     Get file vectors & anchors  ╶┼── │ ─── GET /{modelVersion}/{md5} ──────────────────────────────────────────────┐
│                  │                                                  │                          │                                                  │     Get file SDT for text       ╶┼── │ ─┐                                                                          │
│                  │                                                  │                          │                                                  │     Index items & file chunks   ╶┼───┘  │                                                                          │
│                  │                                                  ├────────── SDT ───────────┤                                                  ├───────── SDT extraction ─────────┤      │                                                                          │
│     Get SDT     ╶┼──── GET <userOrGroupPrefix>/items/{key}/sdt ────▶│       On SDT miss       ╶┼────────── SQS SDT (by attachment MD5) ──────────▶│ Extract SDT if needed            │◀──┐  │                                                                          │
└──────────────────┘         302 → signed S3 URL (zotero-sdt)         │                          │◀─────────────── POST /sdt/lookup ────────────────┼╴  Look up SDT                    │   │  ├─ GET /{md5}/{target}.sdt ───────────────────────────────┐   Amazon S3    │
                         202 → retry with backoff (start at 1 s)      │                          │        SDT records + signed original URL         │     Ready: fetch only to embed  ╶┼── │ ─┘                               ┌───────────────────┬─────▼──────┬─────────▼─────────┐
                                                                      │                          │                                                  │     Missing: extract original   ╶┼── │ ─── GET /{md5} (signed URL) ────▶│ zoterofilestorage │ zotero-sdt │ zotero-embeddings │
      Desktop                                                         │                          │◀────────────── POST /sdt/register ───────────────┼╴      Upload & register SDT     ╶┼── │ ─┐                               └───────────────────┴─────▲──────┴─────────▲─────────┘
┌──────────────────┐                                                  ├─────── Embeddings ───────┤                                                  ├────── Embedding generation ──────┤   │  └─ PUT /{md5}/{target}.sdt ───────────────────────────────┘                │
│                  │                                                  │ Redis upgrade candidates │◀──────── POST /embeddings/upgrades/admit ────────┼╴ Spare generation capacity       │   │                                                                             │
│ Sync embeddings ╶┼────── GET <userOrGroupPrefix>/embeddings ───────▶│ If generation is behind ┬┼─────── SQS live / backfill (by libraryID) ──────▶│ Generate missing embeddings      │   │                                                                             │
│    Wake sync     │◀───── embeddingsUpdated (via stream-server) ─────┼╴    Publish results     ││◀ POST /embeddings/libraries/{libraryID}/process ─┼╴↻ Send results, get next batch   │   │                                                                             │
│                  │    ┄┄── Online search, edits or file uploads ───▶┼─────────────────────────┘│                                                  │     Item: reuse or embed         │   │                                                                             │
│  Get attachment  │                                                  │                          │◀────── POST /embeddings/attachments/lookup ──────┼╴    Attachment: reuse if ready   │   │                                                                             │
│ embeddings file ╶┼─ GET <userOrGroupPrefix>/items/{key}/embeddings ▶│                          │                                                  │       On miss: get SDT to embed ╶┼───┘                                                                             │
└──────────────────┘     302 → signed S3 URL (zotero-embeddings)      │                          │◀───── POST /embeddings/attachments/register ─────┼╴        Embed, upload, register ╶┼──────── PUT /{modelVersion}/{md5} ──────────────────────────────────────────────┘
                                                                      └─────────────┬────────────┘                                                  └──────────────────────────────────┘
                                                                                    │
                                                                                    │   MySQL
                                                      ┌─────────────────────────────┴──────────────────────────────────────┐
                                                      │ Master · shared by file MD5 │ Shard · library results and progress │
                                                      ├─────────────────────────────┼──────────────────────────────────────┤
                                                      │           sdtFiles          │            itemEmbeddings            │
                                                      │     attachmentEmbeddings    │       itemAttachmentEmbeddings       │
                                                      │                             │        libraryEmbeddingModels        │
                                                      │                             │   shardLibraries.embeddingsVersion   │
                                                      └─────────────────────────────┴──────────────────────────────────────┘
```



## Dataserver

### On-demand embedding generation

**Desktop.** Opting in starts embedding sync for all eligible libraries, including groups. After each ordinary sync, desktop calls GET `<userOrGroupPrefix>/embeddings` for its active model and any model being prepared.

**Online search.** Online search keeps generation and indexing active for 90 days after the library’s last search.

**File uploads.** Uploading a PDF after its metadata has synced can leave the item version unchanged. Dataserver records pending uploads so generation can resume without rescanning the library.

**Generation priority.** Each library/model starts on the backfill FIFO, including after purge. Once its first metadata scan completes, new work goes to the live FIFO.

### Group libraries

Only members with file access can trigger generation, sync embeddings, or search online, even for regular items, notes, and annotations in public groups.

SDT follows the original attachment’s download permissions.

### Purge

A library’s **search index** can be purged after 180 days without online search, even if desktop still requests embeddings.

A library’s **item embeddings for a model** can be purged after 180 days without requests from either desktop or online search.

Purging a library preserves its shared S3 files. Attachment embeddings can be purged once Zotero retires their `modelVersion`, and older SDT once a newer extraction of the same file succeeds.

### Important decisions

`embeddingsVersion` is introduced to avoid relying on the library’s version so publishing embeddings doesn’t interfere with ordinary sync and the semantic layer stays clearly separate. Additionally, unlike ordinary sync, embeddings flow only from Dataserver to the client.

`modelVersion` only represents the model and specifically embedding compatibility. Changes to SDT extraction, chunking, or metadata fields can roll out at any time without requiring a new `modelVersion` by themselves. Existing libraries pick up these improvements when a model upgrade regenerates their embeddings.

Just like attachments, SDT files and attachment embeddings are shared across libraries when the attachment MD5 matches. They’re stored in S3 and registered in the master database. Within each library, every uploaded attachment item still gets its own success or failure record per model, even if the file type is unsupported.

The MD5 covers the whole ZIP. In the unlikely case that two attachments select different main files from identical ZIPs, both can receive SDT for whichever file was extracted first.

## Semantic-processor

SDT extraction is CPU-heavy and embedding generation is GPU-heavy. On one EC2 instance, the CPU can extract one document while the GPU embeds another, making better use of compute as long as extraction keeps up with the GPU.

The planned deployment uses a pool of semantic-processor workers, with a load balancer routing `POST /search` to query instances in the pool.

### Embedding generation

Each worker processes multiple libraries concurrently in 60-second turns, one model per turn. The pool takes live work first, then backfills. Each FIFO groups jobs by library, so a library’s live edits can run alongside its model upgrade when capacity allows. At the time limit, the worker finishes its current item. It requeues unfinished work on the same FIFO for any worker to resume, then deletes the current message.

Workers process metadata changes, then pending uploads. Replacements that change the attachment MD5 or MIME type get a new item version and need no pending row. While online search is active, each such replacement and the first pending upload per model trigger generation. Desktop sync and online search can retry pending uploads even when metadata coverage is current.

Regular items, notes, and annotations get one vector each for nonempty input. Oversized text is truncated before embedding. Unchanged input reuses its vector when available. Attachments get one vector per SDT chunk. Each library adopts shared attachment embeddings on its own turn. A successful empty result needs no S3 file.

On `POST /embeddings/libraries/{libraryID}/process`, Dataserver publishes a result only if it still matches the item. Generation advances only through confirmed results, including published file failures. A later scan revisits a published file failure only when a shared success is available. A service failure leaves the attachment pending for retry while the worker continues with later uploads.

### Indexing

Online search uses a separate queue to build or rebuild Elasticsearch from published embeddings in SQL and S3. This keeps index writes off Dataserver’s request path. Semantic-processor also runs the query model, so Dataserver gets ranked hits in one call.

The feed supplies item text and vectors. The indexer reads attachment vectors and anchors from the embedding file, then resolves the anchors against SDT for passage text. Correcting an author’s name can require refreshing search keywords even when the vector stays the same.

The worker acknowledges a page on its next `POST /embeddings/libraries/{libraryID}/index` only after all changes are visible in Elasticsearch, including every attachment chunk. Deleted results disappear from the feed, so Dataserver sends cleanup hints on the indexing FIFO.

### SDT

For clients, Dataserver serves the newest successful SDT. If only a failure is recorded for the file type, Dataserver returns it. On a miss, it queues extraction on a separate FIFO grouped by attachment MD5.

For workers, `POST /sdt/lookup` returns the source and all SDT records for the file. The worker chooses the extractor version, reuses a matching SDT, and extracts only if that version has no recorded success or failure.

Clients and indexers must keep reading older SDT formats and support new ones before workers publish them.

## Desktop

Desktop searches all libraries locally with one model. Embedding sync continues until disabled or the model retires, even if the user stops searching.

`embeddingsUpdated` tells desktop which library and model changed. Desktop pulls through the highest notified `embeddingsVersion` without renewing demand or requesting generation. It saves item vectors with the feed and downloads attachment embeddings separately.

### Expected SQLite layout from a sync perspective

```sql
CREATE TABLE embeddings.embeddingDevice (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    activeModelVersion INTEGER,
    preparingModelVersion INTEGER,
    retired INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE embeddings.embeddingLibraries (
    libraryID INTEGER PRIMARY KEY,
    lastSemanticSearch INTEGER
);

CREATE TABLE embeddings.libraryEmbeddingModels (
    libraryID INTEGER NOT NULL REFERENCES embeddingLibraries(libraryID) ON DELETE CASCADE,
    modelVersion INTEGER NOT NULL,
    syncedEmbeddingsVersion INTEGER NOT NULL DEFAULT 0, -- Advance after saving the final feed page, without waiting for attachment embedding downloads.
    requiredLibraryVersion INTEGER, -- Highest synced item version when preparation starts.
    targetHead INTEGER, -- First publication head covering that version.
    PRIMARY KEY (libraryID, modelVersion)
);

-- Regular items, notes, and annotations leave sourceHash, hasChunks, and failureCode NULL.
-- Attachments always have a sourceHash. On success, hasChunks is 0 or 1 and failureCode is NULL.
-- On failure, hasChunks is NULL and failureCode gives the reason.
CREATE TABLE embeddings.itemEmbeddingResults (
    libraryID INTEGER NOT NULL,
    itemKey TEXT NOT NULL, -- Results can arrive before a local itemID exists.
    modelVersion INTEGER NOT NULL,
    embeddingsVersion INTEGER NOT NULL, -- Empty and failed results keep their version to reject older replays.
    sourceHash TEXT, -- Stored file’s MD5 (whole ZIP if packaged). NULL for text items.
    hasChunks INTEGER, -- 1 = published chunks, possibly awaiting download. 0 = successful empty result.
    failureCode INTEGER,
    pendingDownload INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (libraryID, itemKey, modelVersion),
    FOREIGN KEY (libraryID, modelVersion)
        REFERENCES libraryEmbeddingModels(libraryID, modelVersion) ON DELETE CASCADE
);

CREATE TABLE embeddings.itemEmbeddingVectors (
    libraryID INTEGER NOT NULL,
    itemKey TEXT NOT NULL,
    modelVersion INTEGER NOT NULL,
    vector BLOB NOT NULL,
    PRIMARY KEY (libraryID, itemKey, modelVersion),
    FOREIGN KEY (libraryID, itemKey, modelVersion)
        REFERENCES itemEmbeddingResults(libraryID, itemKey, modelVersion) ON DELETE CASCADE
);

CREATE TABLE embeddings.attachmentEmbeddingChunks (
    libraryID INTEGER NOT NULL,
    itemKey TEXT NOT NULL,
    modelVersion INTEGER NOT NULL,
    chunkIndex INTEGER NOT NULL, -- Zero-based position in the chunk file.
    vector BLOB NOT NULL,
    anchor BLOB NOT NULL,
    PRIMARY KEY (libraryID, modelVersion, itemKey, chunkIndex),
    FOREIGN KEY (libraryID, itemKey, modelVersion)
        REFERENCES itemEmbeddingResults(libraryID, itemKey, modelVersion) ON DELETE CASCADE
);
```

### Special cases

- **Unsynced text edits.** Desktop accepts newer vectors for regular items, notes, and annotations with unsynced edits. For example, a renamed paper is usually more useful matching its old title than disappearing from search. An empty feed result clears the vector. An omitted item keeps it.
- **Replaced attachments.** Passages remain searchable without a local file if the synced attachment MD5 matches the publication. A known replacement hides the old passages.
- **Server-side rewind.** If a library’s `embeddingsVersion` is rolled back, clear that library’s cached embeddings on affected desktops and sync from zero. Reused version numbers can otherwise make stale results look current.

## Mobile/Web Library/MCP

`POST <userOrGroupPrefix>/search` combines keyword and vector search across a library or selected collections.

Search returns ranked item keys. Passage hits also include the file’s MD5 and an anchor. Clients can use the anchor to read the passage from SDT.

The first search starts generation and indexing. The API returns available hits with `partial: true` if generation or indexing is still catching up.

Clients can call `GET /items/{key}/sdt` independently of embedding generation to preview or highlight a passage, or pass its text to an LLM. If SDT is missing, Dataserver queues extraction and the client waits at least one second before retrying.

## Embeddings model upgrade

Assuming the new model offers only an incremental improvement and the old model is still good enough, we can upgrade gradually to avoid spikes in compute demand. Making new items searchable quickly takes priority, even on the old model.

**First use.** Desktop calls `GET <userOrGroupPrefix>/embeddings` without a model. `Zotero-Embedding-Models` lists advertised models that completed the library’s first scan. Desktop picks the supported model covering the most libraries, newest first on ties. With no coverage it requests the newest compatible model.

**Online search.** First search tries covered models, then unfinished backfills with retained demand, then the remaining models, newest first within each group. When Zotero triggers a library upgrade, its next search starts preparing the new model. The old model continues serving searches and generating embeddings for new items. Once the new index catches up, Dataserver switches the library and queues its old Elasticsearch cache for removal.

**Automatic desktop upgrades.** A search in any library within seven days makes the device eligible. Desktop includes `maxModelVersion` when syncing its current model. If a library needs the configured upgrade, Dataserver adds the user to a bounded Redis set.

With spare capacity, a worker asks Dataserver to start one user’s upgrade. Dataserver queues backfills for all eligible libraries missing coverage. Each library’s `clientLastDemand` suppresses repeat automatic backfills for 24 hours across devices and group members. A failed send allows immediate retry on a later sync.

On these requests only the configured target can appear above the current model. Desktop starts syncing it once every eligible library lists it. Manual upgrades bypass admission. Once started, preparation continues regardless of activity.

**Switching.** Desktop syncs both models and keeps searching with the old one. It switches once the new model can encode queries locally and each participating library has synced through the first publication head covering its initial item versions. Previously searchable attachments need a result for the same MD5 and any published chunks downloaded. Empty results and published failures count as complete.

Groups joined during preparation sync the new model without delaying the switch. Leaving a group removes it from the readiness check.

**Retirement.** Desktop stops requesting the old model. Inactive devices wait for the next semantic search before requesting a replacement. The old local model remains searchable while supported.

## Undecided

- Should Dataserver wait briefly for SDT extraction or return `202` and ask the client to retry?
- What precision should we use for SQL storage and for desktop sync (float16 or float32)?
- Beyond collection filtering, what do Web Library, mobile, and MCP need from the online search API?
- When should Zotero trigger an online search model upgrade for a library?
