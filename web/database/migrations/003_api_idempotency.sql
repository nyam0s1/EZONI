-- Idempotency keys for retried mobile mutations (PostgreSQL / Neon).
-- Safe to run more than once.
CREATE TABLE IF NOT EXISTS api_idempotency (
    id BIGSERIAL NOT NULL,
    user_id INTEGER NOT NULL,
    idempotency_key VARCHAR(100) NOT NULL,
    request_hash CHAR(64) NOT NULL,
    response_status INTEGER NULL DEFAULT NULL,
    response_body TEXT NULL DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT (CURRENT_TIMESTAMP AT TIME ZONE 'Africa/Nairobi'),
    completed_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    CONSTRAINT uq_api_idempotency_user_key UNIQUE (user_id, idempotency_key),
    CONSTRAINT fk_api_idempotency_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_api_idempotency_created ON api_idempotency (created_at);
