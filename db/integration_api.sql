-- integration_api.sql: per-call rating, Integration API v1 (scoped keys, request log,
-- idempotency) and webhooks. Idempotent; runs on every install/upgrade.
-- Only touches tables that exist in both editions (cdr_lega, api_key) plus new tables,
-- so it is CE-safe.

-- ── Per-call rating ─────────────────────────────────────────────────────────
-- sip_domain: the calling user's SIP domain (cdr_csv field 17), which identifies the
-- tenant now that two tenants may hold the same extension number.
ALTER TABLE cdr_lega ADD COLUMN IF NOT EXISTS sip_domain VARCHAR(128) NULL DEFAULT NULL;
ALTER TABLE cdr_lega ADD COLUMN IF NOT EXISTS tenant_id INT NULL DEFAULT NULL;
ALTER TABLE cdr_lega ADD COLUMN IF NOT EXISTS rate_id INT NULL DEFAULT NULL;
ALTER TABLE cdr_lega ADD COLUMN IF NOT EXISTS destination_prefix VARCHAR(32) NULL DEFAULT NULL;
ALTER TABLE cdr_lega ADD COLUMN IF NOT EXISTS destination_name VARCHAR(128) NULL DEFAULT NULL;
ALTER TABLE cdr_lega ADD COLUMN IF NOT EXISTS rated_seconds INT NULL DEFAULT NULL;
ALTER TABLE cdr_lega ADD COLUMN IF NOT EXISTS free_seconds INT NULL DEFAULT NULL;
ALTER TABLE cdr_lega ADD COLUMN IF NOT EXISTS cost DECIMAL(16,6) NULL DEFAULT NULL;
ALTER TABLE cdr_lega ADD COLUMN IF NOT EXISTS rate_status VARCHAR(16) NULL DEFAULT NULL;
ALTER TABLE cdr_lega ADD COLUMN IF NOT EXISTS rated_at DATETIME NULL DEFAULT NULL;
-- charged: 1 once CallRating (live mode) has deducted this call's cost; guards against
-- charging a call twice and scopes re-rating to calls this engine charged.
ALTER TABLE cdr_lega ADD COLUMN IF NOT EXISTS charged TINYINT(1) NOT NULL DEFAULT 0;
ALTER TABLE cdr_lega ADD INDEX IF NOT EXISTS idx_cdr_tenant_start (tenant_id, start_time);
ALTER TABLE cdr_lega ADD INDEX IF NOT EXISTS idx_cdr_rate_status (rate_status);

-- Free (included) domestic seconds consumed per tenant per month.
CREATE TABLE IF NOT EXISTS billing_rating_usage (
  tenant_id          INT         NOT NULL,
  period             VARCHAR(7)  NOT NULL,
  free_seconds_used  INT         NOT NULL DEFAULT 0,
  PRIMARY KEY (tenant_id, period)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Small key/value store for cursors (e.g. the last rated cdr_lega id).
CREATE TABLE IF NOT EXISTS billing_rating_state (
  name   VARCHAR(64)  NOT NULL PRIMARY KEY,
  value  VARCHAR(255) NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Integration API v1 ──────────────────────────────────────────────────────
ALTER TABLE api_key ADD COLUMN IF NOT EXISTS scopes TEXT NULL DEFAULT NULL;
ALTER TABLE api_key ADD COLUMN IF NOT EXISTS pin_tenant_id INT NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS api_request_log (
  request_log_id  BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
  request_id      VARCHAR(32)  NOT NULL,
  api_key_id      INT          NULL,
  usr_id          INT          NULL,
  tenant_id       INT          NULL,
  method          VARCHAR(8)   NOT NULL,
  path            VARCHAR(255) NOT NULL,
  status          INT          NOT NULL,
  duration_ms     INT          NOT NULL,
  ip              VARCHAR(64)  NULL,
  created         DATETIME     NOT NULL,
  INDEX idx_arl_key (api_key_id, created),
  INDEX idx_arl_created (created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS api_idempotency (
  idempotency_id  BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
  owner           VARCHAR(32)  NOT NULL,
  idem_key        VARCHAR(128) NOT NULL,
  request_hash    CHAR(64)     NOT NULL,
  status          INT          NOT NULL,
  response        MEDIUMTEXT   NULL,
  created         DATETIME     NOT NULL,
  UNIQUE KEY uq_idem (owner, idem_key),
  INDEX idx_idem_created (created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Webhooks ────────────────────────────────────────────────────────────────
-- tenant_id 0 = an administrator's subscription that receives every tenant's events.
CREATE TABLE IF NOT EXISTS webhook (
  webhook_id      INT          NOT NULL AUTO_INCREMENT PRIMARY KEY,
  tenant_id       INT          NOT NULL DEFAULT 0,
  url             VARCHAR(512) NOT NULL,
  description     VARCHAR(255) NULL,
  secret          VARCHAR(64)  NOT NULL,
  events          TEXT         NOT NULL,
  active          TINYINT(1)   NOT NULL DEFAULT 1,
  failing_since   DATETIME     NULL,
  created_by      INT          NULL,
  created         DATETIME     NOT NULL,
  INDEX idx_webhook_tenant (tenant_id, active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS webhook_event (
  event_id   VARCHAR(32)  NOT NULL PRIMARY KEY,
  tenant_id  INT          NULL,
  type       VARCHAR(64)  NOT NULL,
  payload    MEDIUMTEXT   NOT NULL,
  created    DATETIME     NOT NULL,
  INDEX idx_wev_created (created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS webhook_delivery (
  delivery_id      BIGINT       NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id         VARCHAR(32)  NOT NULL,
  webhook_id       INT          NOT NULL,
  status           VARCHAR(16)  NOT NULL DEFAULT 'pending',
  attempt          INT          NOT NULL DEFAULT 0,
  next_attempt_at  DATETIME     NULL,
  last_attempt_at  DATETIME     NULL,
  response_code    INT          NULL,
  duration_ms      INT          NULL,
  error            VARCHAR(255) NULL,
  created          DATETIME     NOT NULL,
  INDEX idx_wdl_due (status, next_attempt_at),
  INDEX idx_wdl_webhook (webhook_id, created)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
