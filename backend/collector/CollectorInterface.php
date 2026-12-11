<?php
declare(strict_types=1);

interface SourceAdapterInterface {
    public function getSourceId(): string;

    /**
     * Metadata persisted into the `sources` table:
     * source_id, name, owner, url, licence_name, licence_url,
     * attribution_text, robots_result, terms_checked_on, terms_notes, is_allowed
     */
    public function getSourceMeta(): array;

    /** Fetch raw payloads from upstream (with polite delay >= 3s, timeout, backoff). */
    public function fetch(): array;

    /** Parse/extract structured items from raw payloads. */
    public function extract(array $raw): array;

    /** Clean, strip HTML, cap lengths, normalize fields, add hashes. */
    public function normalize(array $extracted): array;

    /** Validate normalized records. Returns ['valid' => bool, 'errors' => string[]]. */
    public function validate(array $normalized): array;

    /** Write normalized records into staging table and return a diff summary array. */
    public function toStaging(mysqli $conn, array $normalized): array;

    /** Atomically publish staging records to live table. Returns published row count. */
    public function publish(mysqli $conn, array $normalized): int;
}
