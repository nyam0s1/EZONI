-- Versioned JSON API bearer tokens (PostgreSQL / Neon).
-- Safe to run more than once.
CREATE TABLE IF NOT EXISTS api_tokens (
    id BIGSERIAL NOT NULL,
    user_id INTEGER NOT NULL,
    token_hash CHAR(64) NOT NULL,
    device_name VARCHAR(100) NOT NULL DEFAULT '',
    created_at TIMESTAMP NOT NULL DEFAULT (CURRENT_TIMESTAMP AT TIME ZONE 'Africa/Nairobi'),
    last_used_at TIMESTAMP NULL DEFAULT NULL,
    expires_at TIMESTAMP NOT NULL,
    revoked_at TIMESTAMP NULL DEFAULT NULL,
    PRIMARY KEY (id),
    CONSTRAINT uq_api_tokens_hash UNIQUE (token_hash),
    CONSTRAINT fk_api_tokens_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_api_tokens_user ON api_tokens (user_id);
CREATE INDEX IF NOT EXISTS idx_api_tokens_expires ON api_tokens (expires_at);
