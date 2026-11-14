<?php

namespace App\Search;

/**
 * The one door to search and embeddings. Callers (advisor, internal search,
 * case-study matcher) depend on this interface only. The first
 * implementation (S3) uses MariaDB full-text on the core and public
 * databases; a dedicated search or vector store can replace it later by
 * binding another implementation, without touching callers.
 *
 * Every call is scoped to one tenant. Implementations must never return
 * another tenant's rows.
 */
interface KnowledgeSearch
{
    /** Add or refresh one document in the index. */
    public function index(int $tenantId, string $type, int $id, string $text, array $meta = []): void;

    /** Remove one document from the index. */
    public function forget(int $tenantId, string $type, int $id): void;

    /**
     * Best matches first.
     *
     * @return list<array{type: string, id: int, score: float}>
     */
    public function search(int $tenantId, string $query, array $filters = [], int $limit = 20): array;
}
