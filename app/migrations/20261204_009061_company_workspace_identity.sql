-- Organization memberships remain the canonical authorization records.
CREATE TABLE IF NOT EXISTS cos_company_ownership (
    organization_id VARCHAR(40) NOT NULL,
    owner_user_id BIGINT UNSIGNED NOT NULL,
    creation_key CHAR(32) NOT NULL,
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (organization_id),
    UNIQUE KEY uq_cos_company_creation (owner_user_id, creation_key),
    CONSTRAINT fk_cos_company_owner_org FOREIGN KEY (organization_id) REFERENCES cos_organizations (id),
    CONSTRAINT fk_cos_company_owner_user FOREIGN KEY (owner_user_id) REFERENCES tn_users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS cos_company_invitations (
    id CHAR(32) NOT NULL,
    organization_id VARCHAR(40) NOT NULL,
    email VARCHAR(160) NOT NULL,
    role VARCHAR(80) NOT NULL,
    token_digest CHAR(64) NOT NULL,
    invited_by BIGINT UNSIGNED NOT NULL,
    status ENUM('PENDING', 'ACCEPTED', 'REVOKED') NOT NULL DEFAULT 'PENDING',
    expires_at DATETIME(6) NOT NULL,
    accepted_by BIGINT UNSIGNED NULL,
    created_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY uq_cos_invitation_token (token_digest),
    UNIQUE KEY uq_cos_invitation_email (organization_id, email),
    KEY idx_cos_invitation_org_status (organization_id, status, expires_at),
    CONSTRAINT fk_cos_invitation_org FOREIGN KEY (organization_id) REFERENCES cos_organizations (id),
    CONSTRAINT fk_cos_invitation_inviter FOREIGN KEY (invited_by) REFERENCES tn_users (id),
    CONSTRAINT fk_cos_invitation_recipient FOREIGN KEY (accepted_by) REFERENCES tn_users (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO tn_migrations (migration)
VALUES ('20261204_009061_company_workspace_identity');
