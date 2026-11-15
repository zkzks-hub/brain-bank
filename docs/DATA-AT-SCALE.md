# Data at scale

**Decided 14 Nov 2026 (Saad):** prepare the schema for large data from day
one, so speed does not force a redesign later. Only rules that cost nothing
now are applied; no new infrastructure.

## Rules every table and feature follows

1. **Ids are unsigned BIGINT** (`$table->id()`, `foreignId()`).
2. **Tenant first.** Every tenant-owned table carries `tenant_id`; its unique
   keys and indexes start with `tenant_id`. Each query reads one tenant, so
   the index narrows to that tenant before anything else. Tested in
   `tests/Feature/TenancySchemaTest.php`.
3. **utf8mb4** everywhere, InnoDB.
4. **Big text in its own table.** Hot rows (lists, filters, status, counts)
   stay small. Long bodies (extracted document text, chunks, answers, logs)
   go in a separate table keyed by the row's id, loaded only when needed.
5. **Files on disk, not in the database.** Originals go to the
   `tenant_files` disk, `brain-bank-private/tenants/<tenant_id>/`, outside the
   web root. The database keeps path, size, type and checksum.
6. **Search behind one interface.** Callers use `App\Search\KnowledgeSearch`
   only. The first implementation (S3) is MariaDB full-text. A dedicated
   search engine or vector store replaces it by binding another class; no
   caller changes.
7. **Heavy work is queued.** Imports, extraction, embeddings and publishing
   run as queued jobs on the database queue, worked by `brainbank:work` on its
   own cron line (never inside the scheduler), never inside a web request.
   Every job names a time limit of at most 50 s and ends inside it.
8. **Lists are paginated** with keyset (cursor) pagination on large tables,
   not offset.

## Not now, and when to revisit

No PostgreSQL, Elasticsearch/OpenSearch or vector database yet. Shared hosting
cannot run them, and MariaDB with the rules above holds well into millions of
rows per table. Revisit when one of these is true: full-text search over a
tenant takes more than about 300 ms at the 95th percentile, embeddings exceed
what fits in MariaDB comfortably, or the move to a server we fully control
happens (planned before the second tenant). Because of rules 5 to 7 that move
changes configuration and one implementation class, not the application.
