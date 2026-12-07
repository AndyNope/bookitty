-- ============================================================
-- Bookitty – MariaDB schema
-- Run once: mysql -u dev_bookitty -p dev_bookitty < schema.sql
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ─── users ────────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS users (
    id                  INT            NOT NULL AUTO_INCREMENT,
    email               VARCHAR(255)   NOT NULL,
    name                VARCHAR(255)   NOT NULL DEFAULT '',
    password_hash       VARCHAR(255)   NOT NULL,
    email_confirmed     TINYINT(1)     NOT NULL DEFAULT 0,
    confirmation_token  VARCHAR(64)    DEFAULT NULL,
    role                VARCHAR(20)    NOT NULL DEFAULT 'admin',
    company_id          INT            DEFAULT NULL,
    access_expires_at   TIMESTAMP      NULL DEFAULT NULL,
    session_version     INT UNSIGNED   NOT NULL DEFAULT 0,
    created_at          TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    CONSTRAINT fk_users_company FOREIGN KEY (company_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS company_roles (
    id               INT NOT NULL AUTO_INCREMENT,
    company_id       INT NOT NULL,
    name             VARCHAR(100) NOT NULL,
    base_role        VARCHAR(20) NOT NULL,
    permissions_json TEXT NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_company_role_name (company_id, name),
    CONSTRAINT fk_company_roles_company FOREIGN KEY (company_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS company_memberships (
    company_id        INT          NOT NULL,
    user_id           INT          NOT NULL,
    role              VARCHAR(20)  NOT NULL DEFAULT 'buchhalter',
    permissions_json  TEXT         DEFAULT NULL,
    custom_role_id    INT          DEFAULT NULL,
    access_expires_at TIMESTAMP    NULL DEFAULT NULL,
    created_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (company_id, user_id),
    KEY idx_memberships_user (user_id),
    CONSTRAINT fk_memberships_company FOREIGN KEY (company_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_memberships_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_memberships_role FOREIGN KEY (custom_role_id) REFERENCES company_roles (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS migration_markers (
    marker VARCHAR(100) NOT NULL,
    completed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (marker)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO migration_markers (marker)
SELECT 'company_memberships_v1' WHERE NOT EXISTS (SELECT 1 FROM users);

CREATE TABLE IF NOT EXISTS user_two_factor (
    user_id           INT NOT NULL,
    encrypted_secret  TEXT NOT NULL,
    enabled           TINYINT(1) NOT NULL DEFAULT 0,
    pending_since     DATETIME DEFAULT NULL,
    failed_attempts   INT NOT NULL DEFAULT 0,
    locked_until      DATETIME DEFAULT NULL,
    last_step         BIGINT NOT NULL DEFAULT -1,
    recovery_hashes   TEXT DEFAULT NULL,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_two_factor_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS auth_attempts (
    limiter_key  CHAR(64) NOT NULL,
    failures     INT NOT NULL DEFAULT 0,
    updated_at   DATETIME NOT NULL,
    locked_until DATETIME DEFAULT NULL,
    PRIMARY KEY (limiter_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS company_activity (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id INT NOT NULL,
    actor_id INT DEFAULT NULL,
    action VARCHAR(48) NOT NULL,
    target_type VARCHAR(32) NOT NULL,
    target_id VARCHAR(64) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_activity_company_created (company_id, created_at, id),
    CONSTRAINT fk_activity_company FOREIGN KEY (company_id) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_activity_actor FOREIGN KEY (actor_id) REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── billing_accounts ─────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS billing_accounts (
    company_id                    INT           NOT NULL,
    plan_code                     VARCHAR(20)   NOT NULL DEFAULT 'starter',
    subscription_status           VARCHAR(30)   NOT NULL DEFAULT 'inactive',
    monthly_tokens_remaining      BIGINT UNSIGNED NOT NULL DEFAULT 0,
    purchased_tokens_remaining   BIGINT UNSIGNED NOT NULL DEFAULT 0,
    stripe_customer_id            VARCHAR(100)  DEFAULT NULL,
    stripe_subscription_id        VARCHAR(100)  DEFAULT NULL,
    current_period_end            DATETIME      DEFAULT NULL,
    updated_at                    TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (company_id),
    UNIQUE KEY uq_billing_stripe_customer (stripe_customer_id),
    UNIQUE KEY uq_billing_stripe_subscription (stripe_subscription_id),
    CONSTRAINT fk_billing_company FOREIGN KEY (company_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_token_ledger (
    id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id     INT             NOT NULL,
    entry_type     VARCHAR(24)     NOT NULL,
    token_delta    BIGINT          NOT NULL,
    reference_key  VARCHAR(160)    NOT NULL,
    created_at     TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ai_ledger_reference (reference_key),
    KEY idx_ai_ledger_company_created (company_id, created_at),
    CONSTRAINT fk_ai_ledger_company FOREIGN KEY (company_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ai_token_reservations (
    id                     CHAR(36)        NOT NULL,
    company_id             INT             NOT NULL,
    monthly_reserved       BIGINT UNSIGNED NOT NULL DEFAULT 0,
    purchased_reserved     BIGINT UNSIGNED NOT NULL DEFAULT 0,
    status                 VARCHAR(12)     NOT NULL DEFAULT 'pending',
    created_at             TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ai_reservation_pending (status, created_at),
    CONSTRAINT fk_ai_reservation_company FOREIGN KEY (company_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS stripe_events (
    event_id     VARCHAR(100) NOT NULL,
    processed_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── invitations ─────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS invitations (
    id          INT            NOT NULL AUTO_INCREMENT,
    token       VARCHAR(64)    NOT NULL,
    email       VARCHAR(255)   NOT NULL,
    role        VARCHAR(20)    NOT NULL DEFAULT 'buchhalter',
    invited_by  INT            NOT NULL,
    company_id  INT            NOT NULL,
    custom_role_id INT         DEFAULT NULL,
    access_expires_at TIMESTAMP  NULL DEFAULT NULL,
    used        TINYINT(1)     NOT NULL DEFAULT 0,
    expires_at  TIMESTAMP      NOT NULL,
    created_at  TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inv_token (token),
    KEY idx_inv_email (email),
    CONSTRAINT fk_inv_inviter FOREIGN KEY (invited_by) REFERENCES users (id) ON DELETE CASCADE,
    CONSTRAINT fk_inv_role FOREIGN KEY (custom_role_id) REFERENCES company_roles (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── bookings ─────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS bookings (
    id              VARCHAR(36)    NOT NULL,
    user_id         INT            NOT NULL,
    date            VARCHAR(20)    NOT NULL DEFAULT '',
    description     VARCHAR(500)   NOT NULL DEFAULT '',
    account         VARCHAR(200)   NOT NULL DEFAULT '',
    contra_account  VARCHAR(200)   NOT NULL DEFAULT '',
    category        VARCHAR(100)   NOT NULL DEFAULT '',
    amount          DECIMAL(15,2)  NOT NULL DEFAULT 0.00,
    vat_amount      DECIMAL(15,2)  DEFAULT NULL,
    vat_rate        DECIMAL(5,2)   NOT NULL DEFAULT 0.00,
    currency        VARCHAR(10)    NOT NULL DEFAULT 'CHF',
    payment_status  VARCHAR(20)    NOT NULL DEFAULT 'Offen',
    type            VARCHAR(20)    NOT NULL DEFAULT 'Ausgabe',
    pdf_url         VARCHAR(500)   DEFAULT NULL,
    due_date        VARCHAR(20)    DEFAULT NULL,
    created_at      TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_bookings_user   (user_id),
    KEY idx_bookings_date   (date),
    CONSTRAINT fk_bookings_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── documents ────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS documents (
    id                  VARCHAR(36)    NOT NULL,
    user_id             INT            NOT NULL,
    file_name           VARCHAR(255)   NOT NULL DEFAULT '',
    uploaded_at         VARCHAR(20)    NOT NULL DEFAULT '',
    status              VARCHAR(20)    NOT NULL DEFAULT 'In Prüfung',
    draft_json          TEXT           DEFAULT NULL,
    original_draft_json TEXT           DEFAULT NULL,
    preview_url         VARCHAR(500)   DEFAULT NULL,
    detection           VARCHAR(50)    DEFAULT NULL,
    template_applied    TINYINT(1)     NOT NULL DEFAULT 0,
    vendor_pattern      VARCHAR(255)   DEFAULT NULL,
    created_at          TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_documents_user   (user_id),
    CONSTRAINT fk_documents_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── templates ────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS templates (
    id              INT            NOT NULL AUTO_INCREMENT,
    user_id         INT            NOT NULL,
    pattern         VARCHAR(255)   NOT NULL,
    template_json   TEXT           NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_templates_user_pattern (user_id, pattern),
    CONSTRAINT fk_templates_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── invoices ─────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS invoices (
    id               VARCHAR(36)    NOT NULL,
    user_id          INT            NOT NULL,
    number           VARCHAR(50)    NOT NULL DEFAULT '',
    date             VARCHAR(20)    NOT NULL DEFAULT '',
    due_date         VARCHAR(20)    NOT NULL DEFAULT '',
    status           VARCHAR(20)    NOT NULL DEFAULT 'Entwurf',
    contact_id       VARCHAR(36)    DEFAULT NULL,
    contact_name     VARCHAR(255)   NOT NULL DEFAULT '',
    contact_company  VARCHAR(255)   DEFAULT NULL,
    contact_street   VARCHAR(255)   DEFAULT NULL,
    contact_zip      VARCHAR(20)    DEFAULT NULL,
    contact_city     VARCHAR(100)   DEFAULT NULL,
    contact_country  VARCHAR(10)    NOT NULL DEFAULT 'CH',
    contact_email    VARCHAR(255)   DEFAULT NULL,
    iban             VARCHAR(50)    DEFAULT NULL,
    reference        VARCHAR(100)   DEFAULT NULL,
    items_json       TEXT           NOT NULL DEFAULT '[]',
    currency         VARCHAR(10)    NOT NULL DEFAULT 'CHF',
    vat_included     TINYINT(1)     NOT NULL DEFAULT 0,
    template_id      VARCHAR(36)    DEFAULT NULL,
    notes            TEXT           DEFAULT NULL,
    mahnung_level    TINYINT UNSIGNED DEFAULT NULL,
    mahnung_date     VARCHAR(20)    DEFAULT NULL,
    portal_token     VARCHAR(64)    DEFAULT NULL,
    created_at       TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_invoices_user   (user_id),
    KEY idx_invoices_number (number),
    KEY idx_invoices_token  (portal_token),
    CONSTRAINT fk_invoices_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── offers ───────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS offers (
    id                      VARCHAR(36)    NOT NULL,
    user_id                 INT            NOT NULL,
    number                  VARCHAR(50)    NOT NULL,
    date                    DATE           NOT NULL,
    valid_until             DATE           NOT NULL,
    status                  VARCHAR(20)    NOT NULL DEFAULT 'Entwurf',
    contact_id              VARCHAR(36)    DEFAULT NULL,
    contact_name            VARCHAR(255)   NOT NULL DEFAULT '',
    contact_company         VARCHAR(255)   DEFAULT NULL,
    contact_street          VARCHAR(255)   DEFAULT NULL,
    contact_zip             VARCHAR(20)    DEFAULT NULL,
    contact_city            VARCHAR(100)   DEFAULT NULL,
    contact_country         VARCHAR(10)    NOT NULL DEFAULT 'CH',
    contact_email           VARCHAR(255)   DEFAULT NULL,
    items_json              JSON           DEFAULT NULL,
    currency                VARCHAR(10)    NOT NULL DEFAULT 'CHF',
    notes                   TEXT           DEFAULT NULL,
    converted_to_invoice_id VARCHAR(36)    DEFAULT NULL,
    created_at              TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_offers_user   (user_id),
    KEY idx_offers_number (number),
    CONSTRAINT fk_offers_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── contacts ─────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS contacts (
    id          VARCHAR(36)    NOT NULL,
    user_id     INT            NOT NULL,
    type        VARCHAR(20)    NOT NULL DEFAULT 'Lieferant',
    name        VARCHAR(255)   NOT NULL DEFAULT '',
    company     VARCHAR(255)   DEFAULT NULL,
    email       VARCHAR(255)   DEFAULT NULL,
    phone       VARCHAR(100)   DEFAULT NULL,
    street      VARCHAR(255)   DEFAULT NULL,
    zip         VARCHAR(20)    DEFAULT NULL,
    city        VARCHAR(100)   DEFAULT NULL,
    country     VARCHAR(10)    NOT NULL DEFAULT 'CH',
    uid         VARCHAR(100)   DEFAULT NULL,
    iban        VARCHAR(50)    DEFAULT NULL,
    notes       TEXT           DEFAULT NULL,
    created_at  TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_contacts_user (user_id),
    KEY idx_contacts_name (name),
    CONSTRAINT fk_contacts_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── company_profiles ────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS company_profiles (
    user_id     INT            NOT NULL,
    name        VARCHAR(255)   NOT NULL DEFAULT '',
    street      VARCHAR(255)   NOT NULL DEFAULT '',
    city        VARCHAR(255)   NOT NULL DEFAULT '',
    vat_id      VARCHAR(100)   NOT NULL DEFAULT '',
    email       VARCHAR(255)   NOT NULL DEFAULT '',
    phone       VARCHAR(100)   NOT NULL DEFAULT '',
    iban        VARCHAR(50)    NOT NULL DEFAULT '',
    extra_currencies_enabled TINYINT(1) NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id),
    CONSTRAINT fk_company_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── invoice_audit ────────────────────────────────────────────────────────────
-- Logs every admin-forced status override on a locked invoice.
CREATE TABLE IF NOT EXISTS invoice_audit (
    id          INT            NOT NULL AUTO_INCREMENT,
    invoice_id  VARCHAR(36)    NOT NULL,
    user_id     INT            NOT NULL,
    changed_at  TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    old_status  VARCHAR(20)    NOT NULL,
    new_status  VARCHAR(20)    NOT NULL,
    reason      TEXT           NOT NULL,
    PRIMARY KEY (id),
    KEY idx_audit_invoice (invoice_id),
    CONSTRAINT fk_audit_invoice FOREIGN KEY (invoice_id) REFERENCES invoices (id) ON DELETE CASCADE,
    CONSTRAINT fk_audit_user    FOREIGN KEY (user_id)    REFERENCES users    (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ─── document_training_samples ────────────────────────────────────────────────
-- Stores anonymised import-mapping corrections from opt-in users.
-- Sensitive values (account names, amounts) are NOT stored – only structural
-- fingerprints and column-mapping choices.
CREATE TABLE IF NOT EXISTS document_training_samples (
    id           INT           NOT NULL AUTO_INCREMENT,
    user_id      INT           NULL,          -- NULL = anonymous
    sample_type  VARCHAR(20)   NOT NULL,      -- 'col_mapping' | 'account'
    fingerprint  VARCHAR(500)  NOT NULL,      -- header fingerprint or account code
    payload      JSON          NOT NULL,      -- col mapping or {code, name}
    use_count    INT           NOT NULL DEFAULT 1,
    created_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_sample (sample_type, fingerprint),
    KEY idx_sample_user (user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── expenses ─────────────────────────────────────────────────────────────────
CREATE TABLE IF NOT EXISTS expenses (
    id          VARCHAR(36)    NOT NULL,
    user_id     INT            NOT NULL,
    date        VARCHAR(20)    NOT NULL DEFAULT '',
    amount      DECIMAL(15,2)  NOT NULL DEFAULT 0.00,
    currency    VARCHAR(10)    NOT NULL DEFAULT 'CHF',
    category    VARCHAR(100)   NOT NULL DEFAULT 'Diverses',
    description VARCHAR(500)   NOT NULL DEFAULT '',
    status      VARCHAR(20)    NOT NULL DEFAULT 'Ausstehend',
    receipt_url VARCHAR(500)   DEFAULT NULL,
    approved_by INT            DEFAULT NULL,
    approved_at TIMESTAMP      NULL DEFAULT NULL,
    booking_id  VARCHAR(36)    DEFAULT NULL,
    created_at  TIMESTAMP      NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_expenses_user   (user_id),
    KEY idx_expenses_status (status),
    CONSTRAINT fk_expenses_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stores only explicit Startup Night marketing opt-ins; reward-only addresses are not persisted.
CREATE TABLE IF NOT EXISTS startup_night_marketing_consents (
    email           VARCHAR(254) NOT NULL,
    consented_at    TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    consent_version VARCHAR(30)  NOT NULL,
    source          VARCHAR(80)  NOT NULL DEFAULT 'startup-night-2026',
    PRIMARY KEY (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ─── Integrations: API keys, idempotency, rate limiting, outgoing webhooks ───
CREATE TABLE IF NOT EXISTS api_keys (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id    INT             NOT NULL,
    name          VARCHAR(80)     NOT NULL,
    key_prefix    VARCHAR(16)     NOT NULL,
    key_hash      CHAR(64)        NOT NULL,
    scopes_json   VARCHAR(255)    NOT NULL,
    settings_json VARCHAR(1000)   NOT NULL,
    created_by    INT             DEFAULT NULL,
    last_used_at  DATETIME        DEFAULT NULL,
    revoked_at    DATETIME        DEFAULT NULL,
    created_at    TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_api_keys_hash (key_hash),
    KEY idx_api_keys_company (company_id),
    CONSTRAINT fk_api_keys_company FOREIGN KEY (company_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS api_request_counters (
    api_key_id    BIGINT UNSIGNED NOT NULL,
    window_minute INT UNSIGNED    NOT NULL,
    requests      INT UNSIGNED    NOT NULL DEFAULT 0,
    PRIMARY KEY (api_key_id, window_minute),
    CONSTRAINT fk_api_counters_key FOREIGN KEY (api_key_id) REFERENCES api_keys (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS integration_records (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id   INT             NOT NULL,
    api_key_id   BIGINT UNSIGNED DEFAULT NULL,
    resource     VARCHAR(20)     NOT NULL,
    external_id  VARCHAR(100)    NOT NULL,
    internal_id  VARCHAR(36)     DEFAULT NULL,
    payload_hash CHAR(64)        NOT NULL,
    response_json TEXT           DEFAULT NULL,
    created_at   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_integration_external (company_id, resource, external_id),
    CONSTRAINT fk_integration_company FOREIGN KEY (company_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS webhook_endpoints (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    company_id       INT             NOT NULL,
    url              VARCHAR(500)    NOT NULL,
    secret_enc       VARCHAR(255)    NOT NULL,
    events_json      VARCHAR(500)    NOT NULL,
    active           TINYINT(1)      NOT NULL DEFAULT 1,
    failure_count    INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at       TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_webhook_endpoints_company (company_id, active),
    CONSTRAINT fk_webhook_endpoints_company FOREIGN KEY (company_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS webhook_deliveries (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    endpoint_id  BIGINT UNSIGNED NOT NULL,
    event_id     CHAR(36)        NOT NULL,
    event_type   VARCHAR(40)     NOT NULL,
    payload_json MEDIUMTEXT      NOT NULL,
    success      TINYINT(1)      NOT NULL DEFAULT 0,
    http_status  SMALLINT        DEFAULT NULL,
    error        VARCHAR(255)    DEFAULT NULL,
    created_at   TIMESTAMP       NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_webhook_deliveries_endpoint (endpoint_id, id),
    CONSTRAINT fk_webhook_deliveries_endpoint FOREIGN KEY (endpoint_id) REFERENCES webhook_endpoints (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
