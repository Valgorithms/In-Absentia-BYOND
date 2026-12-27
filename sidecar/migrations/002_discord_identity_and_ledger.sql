-- 002_discord_identity_and_ledger.sql: Discord+BYOND identity, API keys, ACID WU ledger,
-- idempotency keys, Chalice state, Market, Governance, Research Trials, and Contracts Read-Model.

ALTER TABLE accounts ADD COLUMN discord_id TEXT;
ALTER TABLE accounts ADD COLUMN byond_ckey TEXT;

CREATE UNIQUE INDEX IF NOT EXISTS idx_accounts_discord_id ON accounts (discord_id);
CREATE UNIQUE INDEX IF NOT EXISTS idx_accounts_byond_ckey ON accounts (byond_ckey);

CREATE TABLE IF NOT EXISTS api_keys (
    id UUID PRIMARY KEY,
    account_id UUID NOT NULL REFERENCES accounts(id),
    name TEXT NOT NULL,
    key_prefix TEXT NOT NULL,
    key_hash TEXT UNIQUE NOT NULL,
    scopes JSONB NOT NULL DEFAULT '["read","write"]',
    revoked_at TIMESTAMPTZ,
    last_used_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS ledger_idempotency_keys (
    idempotency_key TEXT PRIMARY KEY,
    event_type TEXT NOT NULL,
    response_json JSONB NOT NULL DEFAULT '{}',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS zone_chalice_state (
    zone_id UUID PRIMARY KEY REFERENCES zones(id),
    mana_charge NUMERIC NOT NULL DEFAULT 100,
    mana_capacity NUMERIC NOT NULL DEFAULT 100,
    ward_radius NUMERIC NOT NULL DEFAULT 18,
    miasma_pressure NUMERIC NOT NULL DEFAULT 0.15,
    resurrection_stability NUMERIC NOT NULL DEFAULT 1.0,
    open_contract_id UUID,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS account_skillpoints (
    account_id UUID PRIMARY KEY REFERENCES accounts(id),
    banked INT NOT NULL DEFAULT 0,
    invested INT NOT NULL DEFAULT 0,
    lifetime_earned INT NOT NULL DEFAULT 0
);

CREATE TABLE IF NOT EXISTS account_knowledge_library (
    account_id UUID NOT NULL REFERENCES accounts(id),
    knowledge_id TEXT NOT NULL,
    first_acquired_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    first_acquired_by UUID,
    PRIMARY KEY (account_id, knowledge_id)
);

CREATE TABLE IF NOT EXISTS contracts_read_model (
    id UUID PRIMARY KEY,
    owner_id UUID NOT NULL REFERENCES characters(id),
    zone_id UUID REFERENCES zones(id),
    type TEXT NOT NULL,
    knowledge_variant TEXT,
    target_knowledge TEXT,
    commitment_category TEXT NOT NULL DEFAULT 'PHYSICAL_LABOR',
    status TEXT NOT NULL DEFAULT 'ACTIVE',
    pause_reason TEXT,
    pause_detail JSONB,
    paused_at TIMESTAMPTZ,
    pause_deadline TIMESTAMPTZ,
    effort_required NUMERIC NOT NULL DEFAULT 100,
    effort_invested NUMERIC NOT NULL DEFAULT 0,
    drain_rate NUMERIC NOT NULL DEFAULT 1.0,
    contribution_mode TEXT NOT NULL DEFAULT 'OWNER_ONLY',
    contributors_json JSONB NOT NULL DEFAULT '[]',
    infrastructure_json JSONB NOT NULL DEFAULT '[]',
    inputs_json JSONB NOT NULL DEFAULT '[]',
    output_spec_json JSONB NOT NULL DEFAULT '{}',
    location_json JSONB NOT NULL DEFAULT '{}',
    wu_total NUMERIC NOT NULL DEFAULT 0,
    tax_rate NUMERIC NOT NULL DEFAULT 0.05,
    warnings_json JSONB NOT NULL DEFAULT '[]',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    started_at TIMESTAMPTZ,
    completed_at TIMESTAMPTZ,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_contracts_rm_status ON contracts_read_model (status);
CREATE INDEX IF NOT EXISTS idx_contracts_rm_zone ON contracts_read_model (zone_id, status);

CREATE TABLE IF NOT EXISTS research_trials (
    id UUID PRIMARY KEY,
    contract_id UUID NOT NULL,
    character_id UUID NOT NULL REFERENCES characters(id),
    target_knowledge TEXT,
    parameters_json JSONB NOT NULL,
    materials_consumed_json JSONB NOT NULL DEFAULT '[]',
    materials_produced_json JSONB NOT NULL DEFAULT '[]',
    observations_json JSONB NOT NULL DEFAULT '[]',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_research_trials_char ON research_trials (character_id, target_knowledge);

CREATE TABLE IF NOT EXISTS wu_transactions (
    id UUID PRIMARY KEY,
    idempotency_key TEXT UNIQUE,
    timestamp TIMESTAMPTZ NOT NULL DEFAULT now(),
    from_type TEXT NOT NULL,
    from_id TEXT NOT NULL,
    to_type TEXT NOT NULL,
    to_id TEXT NOT NULL,
    amount NUMERIC NOT NULL,
    reason TEXT NOT NULL,
    contract_id UUID,
    metadata_json JSONB NOT NULL DEFAULT '{}'
);

CREATE INDEX IF NOT EXISTS idx_wu_tx_from ON wu_transactions (from_type, from_id);
CREATE INDEX IF NOT EXISTS idx_wu_tx_to ON wu_transactions (to_type, to_id);

CREATE TABLE IF NOT EXISTS market_listings (
    id UUID PRIMARY KEY,
    seller_id UUID NOT NULL REFERENCES characters(id),
    buyer_id UUID REFERENCES characters(id),
    item_id UUID NOT NULL REFERENCES inventory_items(id),
    item_type TEXT NOT NULL,
    item_subtype TEXT,
    quality TEXT,
    price_wu NUMERIC NOT NULL,
    quantity INT NOT NULL DEFAULT 1,
    status TEXT NOT NULL DEFAULT 'active',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    sold_at TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS idx_market_listings_status ON market_listings (status);

CREATE TABLE IF NOT EXISTS governance_offices (
    id UUID PRIMARY KEY,
    zone_id UUID NOT NULL REFERENCES zones(id),
    title TEXT NOT NULL,
    holder_id UUID REFERENCES characters(id),
    term_start TIMESTAMPTZ,
    term_end TIMESTAMPTZ,
    powers_json JSONB NOT NULL DEFAULT '[]'
);

CREATE TABLE IF NOT EXISTS elections (
    id UUID PRIMARY KEY,
    office_id UUID NOT NULL REFERENCES governance_offices(id),
    zone_id UUID NOT NULL REFERENCES zones(id),
    status TEXT NOT NULL DEFAULT 'open',
    voting_start TIMESTAMPTZ NOT NULL DEFAULT now(),
    voting_end TIMESTAMPTZ,
    candidates_json JSONB NOT NULL DEFAULT '[]',
    results_json JSONB NOT NULL DEFAULT '{}'
);

CREATE TABLE IF NOT EXISTS election_votes (
    election_id UUID NOT NULL REFERENCES elections(id),
    voter_character_id UUID NOT NULL REFERENCES characters(id),
    candidate_character_id TEXT NOT NULL,
    cast_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (election_id, voter_character_id)
);

CREATE TABLE IF NOT EXISTS governance_policies (
    id UUID PRIMARY KEY,
    zone_id UUID NOT NULL REFERENCES zones(id),
    office_id UUID NOT NULL REFERENCES governance_offices(id),
    proposed_by UUID NOT NULL REFERENCES characters(id),
    policy_type TEXT NOT NULL,
    payload_json JSONB NOT NULL DEFAULT '{}',
    status TEXT NOT NULL DEFAULT 'enacted',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS world_events (
    id UUID PRIMARY KEY,
    zone_id UUID REFERENCES zones(id),
    event_type TEXT NOT NULL,
    summary TEXT NOT NULL,
    payload_json JSONB NOT NULL DEFAULT '{}',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS raids (
    id UUID PRIMARY KEY,
    zone_id UUID NOT NULL REFERENCES zones(id),
    scheduled_at TIMESTAMPTZ NOT NULL,
    status TEXT NOT NULL DEFAULT 'scheduled',
    threat_level NUMERIC NOT NULL DEFAULT 1.0,
    scaling_factors_json JSONB NOT NULL DEFAULT '{}',
    outcome_json JSONB NOT NULL DEFAULT '{}',
    resolved_at TIMESTAMPTZ
);
