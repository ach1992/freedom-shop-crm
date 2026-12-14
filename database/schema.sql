-- Apply only to the independently owned analytics database.
CREATE TABLE IF NOT EXISTS growth_instance_state (
    instance_key VARBINARY(255) NOT NULL PRIMARY KEY,
    attempt_source CHAR(64) CHARACTER SET ascii NOT NULL,
    attempt_started BIGINT UNSIGNED NOT NULL,
    attempt_finished BIGINT UNSIGNED NULL,
    attempt_status VARCHAR(16) CHARACTER SET ascii NOT NULL,
    attempt_error JSON NULL,
    good_source CHAR(64) CHARACTER SET ascii NULL,
    good_cutoff BIGINT UNSIGNED NULL,
    good_result JSON NULL
) ENGINE=InnoDB;

-- Independent last-good aggregate decision review, with the same snapshot
-- publication contract as lifecycle refresh. Additive on installed CRM.
CREATE TABLE IF NOT EXISTS growth_review_state LIKE growth_instance_state;

-- One transaction boundary for CRM-owned planning records and explicit
-- coverage. An uninitialized/unknown list is not verified empty.
CREATE TABLE IF NOT EXISTS growth_planning_state (
    id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
    reservations_known TINYINT(1) NOT NULL DEFAULT 0 CHECK (reservations_known IN (0,1)),
    test_accounts_known TINYINT(1) NOT NULL DEFAULT 0 CHECK (test_accounts_known IN (0,1))
) ENGINE=InnoDB;
INSERT INTO growth_planning_state (id) VALUES (1) ON DUPLICATE KEY UPDATE id=id;

-- Hash keys allow exact case-sensitive operator-defined identifiers
-- without a new arbitrary campaign/proposal name length ceiling.
CREATE TABLE IF NOT EXISTS growth_campaign_reservation (
    campaign_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    campaign_id TEXT NOT NULL,
    instance_key VARBINARY(255) NOT NULL,
    measurement_end BIGINT NULL CHECK (measurement_end > 0),
    is_protected TINYINT(1) NOT NULL DEFAULT 1 CHECK (is_protected IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS growth_campaign_arm (
    campaign_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    user_id BIGINT NOT NULL CHECK (user_id > 0),
    arm ENUM('treatment','control') NOT NULL CHECK (arm IN ('treatment','control')),
    PRIMARY KEY (campaign_key,user_id),
    KEY growth_campaign_arm_user (user_id),
    FOREIGN KEY (campaign_key) REFERENCES growth_campaign_reservation(campaign_key)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS growth_planning_test_account (
    user_id BIGINT NOT NULL PRIMARY KEY CHECK (user_id > 0)
) ENGINE=InnoDB;
CREATE TABLE IF NOT EXISTS growth_planning_proposal (
    proposal_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    proposal_id TEXT NOT NULL,
    instance_key VARBINARY(255) NOT NULL,
    behaviors JSON NULL,
    min_elapsed_days_exclusive BIGINT NULL CHECK (min_elapsed_days_exclusive >= 0),
    max_elapsed_days_inclusive BIGINT NULL CHECK (max_elapsed_days_inclusive >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Explicit operator scenarios, never inferred costs or an alternate checkout.
-- Independent records can be reused across revisions of a planning proposal.
CREATE TABLE IF NOT EXISTS growth_economic_scenario (
    scenario_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    scenario_id TEXT NOT NULL,
    instance_key VARBINARY(255) NOT NULL,
    proposal_id TEXT NULL,
    route TEXT NOT NULL,
    plan_id BIGINT NULL CHECK (plan_id > 0),
    catalogue_price_toman BIGINT NULL CHECK (catalogue_price_toman >= 0),
    quote_observed_at BIGINT NULL CHECK (quote_observed_at > 0),
    observation_days BIGINT NULL CHECK (observation_days > 0),
    offer_discount_cap_toman BIGINT NULL CHECK (offer_discount_cap_toman >= 0),
    hypothetical_population BIGINT NULL CHECK (hypothetical_population >= 0),
    treatment_basis_points SMALLINT UNSIGNED NULL CHECK (treatment_basis_points <= 10000),
    fixed_incremental_toman BIGINT NULL CHECK (fixed_incremental_toman >= 0),
    capacity_conversions BIGINT NULL CHECK (capacity_conversions >= 0),
    target_half_width_bps SMALLINT UNSIGNED NULL CHECK (target_half_width_bps BETWEEN 1 AND 10000),
    evidence_ref TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS growth_economic_arm (
    scenario_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    arm ENUM('ordinary','offer') NOT NULL CHECK (arm IN ('ordinary','offer')),
    conversion_bps SMALLINT UNSIGNED NULL CHECK (conversion_bps <= 10000),
    payable_toman BIGINT NULL CHECK (payable_toman >= 0),
    refund_toman BIGINT NULL CHECK (refund_toman >= 0),
    provisioning_toman BIGINT NULL CHECK (provisioning_toman >= 0),
    traffic_toman BIGINT NULL CHECK (traffic_toman >= 0),
    payment_fees_toman BIGINT NULL CHECK (payment_fees_toman >= 0),
    support_toman BIGINT NULL CHECK (support_toman >= 0),
    other_toman BIGINT NULL CHECK (other_toman >= 0),
    per_assigned_toman BIGINT NULL CHECK (per_assigned_toman >= 0),
    new_cash_toman BIGINT NULL CHECK (new_cash_toman >= 0),
    wallet_debit_toman BIGINT NULL CHECK (wallet_debit_toman >= 0),
    service_reward_toman BIGINT UNSIGNED NULL,
    PRIMARY KEY (scenario_key,arm),
    FOREIGN KEY (scenario_key) REFERENCES growth_economic_scenario(scenario_key),
    CHECK (payable_toman IS NULL OR refund_toman IS NULL OR refund_toman <= payable_toman)
) ENGINE=InnoDB;

-- Explicit measurement bindings reference the existing immutable arms.
-- Protection changes and report reads never modify these records.
CREATE TABLE IF NOT EXISTS growth_campaign_measurement (
    campaign_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    source_database TEXT NOT NULL,
    source_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    start_epoch BIGINT NOT NULL CHECK (start_epoch > 0),
    admission_days BIGINT NOT NULL CHECK (admission_days > 0),
    primary_endpoint ENUM('unique_positive_completed_buy','unique_positive_completed_buy_or_renew') NOT NULL,
    scope_server_ids JSON NULL,
    binding ENUM('scheduled','manual','unbound') NOT NULL,
    rule_id BIGINT NULL CHECK (rule_id > 0),
    broadcast_id BIGINT NULL CHECK (broadcast_id > 0),
    automation_id BIGINT NULL CHECK (automation_id > 0),
    template_id BIGINT NULL CHECK (template_id > 0),
    FOREIGN KEY (campaign_key) REFERENCES growth_campaign_reservation(campaign_key),
    CHECK ((binding='scheduled' AND rule_id IS NOT NULL AND broadcast_id IS NOT NULL AND automation_id IS NOT NULL AND template_id IS NOT NULL)
        OR (binding='manual' AND rule_id IS NOT NULL AND broadcast_id IS NOT NULL AND automation_id IS NULL AND template_id IS NULL)
        OR (binding='unbound' AND rule_id IS NULL AND broadcast_id IS NULL AND automation_id IS NULL AND template_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Supplemental occurrence metadata only; original measurement/arms remain
-- unchanged. Applying this CREATE to an installed P7 schema is additive.
CREATE TABLE IF NOT EXISTS growth_campaign_journey (
    campaign_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    source_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    measurement_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    original_broadcast_id BIGINT NOT NULL CHECK (original_broadcast_id > 0),
    rule_id BIGINT NOT NULL CHECK (rule_id > 0),
    occurrences JSON NOT NULL,
    FOREIGN KEY (campaign_key) REFERENCES growth_campaign_reservation(campaign_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- One private coordinator journal: Native reconciliation or atomic CRM record receipt.
-- Typed intents retain their exact private request; temporary Native request payloads are cleared on receipt.
-- Installation-local registry intents have NULL Native actor fields.
CREATE TABLE IF NOT EXISTS growth_operation (
    operation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    instance_key VARBINARY(255) NOT NULL,
    source_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id BIGINT NULL,
    actor_row_id BIGINT NULL,
    domain ENUM('native','crm') NOT NULL DEFAULT 'native',
    record_key CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    working_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    working_revision CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    mode VARCHAR(16) CHARACTER SET ascii NOT NULL,
    operation_action VARCHAR(24) CHARACTER SET ascii NOT NULL,
    native_action ENUM('apply','activate') NULL,
    result_kind VARCHAR(24) CHARACTER SET ascii NOT NULL,
    native_token CHAR(24) CHARACTER SET ascii COLLATE ascii_bin NULL,
    request_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    approval_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    preview_evidence JSON NOT NULL,
    request_payload JSON NULL, -- exact pending approved request; cleared on confirmed receipt
    first_readback JSON NULL,
    created_at DATETIME(6) NOT NULL DEFAULT UTC_TIMESTAMP(6),
    completed_at DATETIME(6) NULL,
    result JSON NULL,
    -- Explicit durable intent; NULL state identifies a historical/direct receipt.
    intent_state ENUM('prepared','ready','admitted','review_required','failed','cancelled') NULL,
    intent_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    intent_payload JSON NULL,
    intent_preview JSON NULL,
    intent_error JSON NULL,
    prepared_by JSON NULL,
    executed_by JSON NULL,
    intent_updated_at DATETIME(6) NULL,
    KEY growth_operation_history(instance_key,source_id,actor_id,actor_row_id,created_at,operation_id),
    KEY growth_operation_record(domain,mode,record_key,instance_key)
) ENGINE=InnoDB;

-- Confirmed structural migration progress. Only the independent CRM schema
-- is eligible; fresh installations record applied migrations on qualification.
CREATE TABLE IF NOT EXISTS growth_schema_migration (
    migration_id VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    migration_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    started_at DATETIME(6) NOT NULL DEFAULT UTC_TIMESTAMP(6),
    completed_at DATETIME(6) NULL
) ENGINE=InnoDB;

-- Material execution/reconciliation attempts, not duplicate intent payloads.
CREATE TABLE IF NOT EXISTS growth_operation_attempt (
    attempt_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    operation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    action ENUM('execute','retry','reconcile') NOT NULL,
    intent_revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    approval_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    actor JSON NOT NULL,
    started_at DATETIME(6) NOT NULL DEFAULT UTC_TIMESTAMP(6),
    finished_at DATETIME(6) NULL,
    outcome JSON NULL,
    KEY growth_operation_attempt_history(operation_id,attempt_id),
    FOREIGN KEY (operation_id) REFERENCES growth_operation(operation_id)
) ENGINE=InnoDB;

-- Plan metadata and reserved stable step identities; the operation journal owns effects.
CREATE TABLE IF NOT EXISTS growth_operation_plan (
    plan_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    instance_key VARBINARY(255) NOT NULL,
    source_id CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id BIGINT NOT NULL,
    actor_row_id BIGINT NOT NULL,
    initial_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    revision CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    definition JSON NOT NULL,
    prepared_by JSON NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT UTC_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT UTC_TIMESTAMP(6),
    KEY growth_plan_history(instance_key,source_id,actor_id,actor_row_id,created_at,plan_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS growth_operation_plan_step (
    operation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    plan_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    KEY growth_plan_step_plan(plan_id,operation_id),
    FOREIGN KEY (plan_id) REFERENCES growth_operation_plan(plan_id)
) ENGINE=InnoDB;
