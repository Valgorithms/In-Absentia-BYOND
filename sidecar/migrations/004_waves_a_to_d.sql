-- 004_waves_a_to_d.sql: Standing orders, treasury bounties, escrowed contract wages,
-- market commission buy orders, secret discovery tracking, soul echoes, heirlooms,
-- great works progress, procedural frontier rings, living chronicle, election candidates,
-- and zone civic armory.

ALTER TABLE characters ADD COLUMN wu_earned_total NUMERIC NOT NULL DEFAULT 0;
ALTER TABLE characters ADD COLUMN attuned_echo_id UUID;
ALTER TABLE characters ADD COLUMN life_stage TEXT NOT NULL DEFAULT 'YOUTH';

CREATE TABLE IF NOT EXISTS standing_orders (
    character_id UUID PRIMARY KEY REFERENCES characters(id),
    priority_list_json JSONB NOT NULL DEFAULT '["CHALICE","REPAIR","GATHER","REST"]',
    rest_stamina_threshold NUMERIC NOT NULL DEFAULT 25.0,
    miasma_retreat_threshold NUMERIC NOT NULL DEFAULT 0.65,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS treasury_bounties (
    id UUID PRIMARY KEY,
    zone_id UUID NOT NULL REFERENCES zones(id),
    created_by UUID NOT NULL REFERENCES characters(id),
    title TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    reward_wu NUMERIC NOT NULL,
    target_contract_type TEXT,
    target_item_type TEXT,
    required_quantity INT NOT NULL DEFAULT 1,
    status TEXT NOT NULL DEFAULT 'open',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    closed_at TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS idx_treasury_bounties_zone_status ON treasury_bounties (zone_id, status);

CREATE TABLE IF NOT EXISTS bounty_claims (
    id UUID PRIMARY KEY,
    bounty_id UUID NOT NULL REFERENCES treasury_bounties(id),
    character_id UUID NOT NULL REFERENCES characters(id),
    amount_wu NUMERIC NOT NULL,
    transaction_id UUID NOT NULL,
    evidence_json JSONB NOT NULL DEFAULT '{}',
    claimed_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS escrowed_contract_wages (
    contract_id UUID PRIMARY KEY,
    owner_character_id UUID NOT NULL REFERENCES characters(id),
    total_wu NUMERIC NOT NULL,
    remaining_wu NUMERIC NOT NULL,
    status TEXT NOT NULL DEFAULT 'escrowed',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    settled_at TIMESTAMPTZ
);

CREATE TABLE IF NOT EXISTS commission_orders (
    id UUID PRIMARY KEY,
    buyer_character_id UUID NOT NULL REFERENCES characters(id),
    fulfiller_character_id UUID REFERENCES characters(id),
    item_type TEXT NOT NULL,
    min_quality TEXT NOT NULL DEFAULT 'COMMON',
    required_rune TEXT,
    quantity INT NOT NULL DEFAULT 1,
    reward_wu NUMERIC NOT NULL,
    status TEXT NOT NULL DEFAULT 'open',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    fulfilled_at TIMESTAMPTZ
);

CREATE INDEX IF NOT EXISTS idx_commission_orders_status ON commission_orders (status);

CREATE TABLE IF NOT EXISTS discovered_secrets (
    account_id UUID NOT NULL REFERENCES accounts(id),
    secret_category TEXT NOT NULL,
    secret_id TEXT NOT NULL,
    discovered_by UUID REFERENCES characters(id),
    discovered_via TEXT NOT NULL DEFAULT 'EXPLORATION',
    discovered_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (account_id, secret_category, secret_id)
);

CREATE TABLE IF NOT EXISTS soul_echoes (
    id UUID PRIMARY KEY,
    account_id UUID NOT NULL REFERENCES accounts(id),
    source_character_id UUID REFERENCES characters(id),
    source_character_name TEXT NOT NULL,
    discipline TEXT NOT NULL,
    bonus_type TEXT NOT NULL,
    bonus_value NUMERIC NOT NULL DEFAULT 0.05,
    epitaph TEXT NOT NULL DEFAULT '',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_soul_echoes_account ON soul_echoes (account_id);

CREATE TABLE IF NOT EXISTS heirloom_records (
    id UUID PRIMARY KEY,
    item_id TEXT UNIQUE NOT NULL,
    item_name TEXT NOT NULL,
    item_type TEXT NOT NULL,
    quality TEXT NOT NULL DEFAULT 'SUPERIOR',
    forged_by_character_id UUID REFERENCES characters(id),
    forged_by_name TEXT NOT NULL DEFAULT 'Unknown Artisan',
    owners_json JSONB NOT NULL DEFAULT '[]',
    contracts_completed INT NOT NULL DEFAULT 0,
    raids_defended INT NOT NULL DEFAULT 0,
    fabled_bonus_json JSONB NOT NULL DEFAULT '{}',
    awakened_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS great_works_progress (
    id TEXT PRIMARY KEY,
    zone_id UUID REFERENCES zones(id),
    current_stage INT NOT NULL DEFAULT 0,
    total_stages INT NOT NULL DEFAULT 3,
    treasury_wu_funded NUMERIC NOT NULL DEFAULT 0,
    treasury_wu_required NUMERIC NOT NULL DEFAULT 500,
    effort_invested NUMERIC NOT NULL DEFAULT 0,
    effort_required NUMERIC NOT NULL DEFAULT 1000,
    materials_contributed_json JSONB NOT NULL DEFAULT '{}',
    status TEXT NOT NULL DEFAULT 'planned',
    completed_at TIMESTAMPTZ,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS frontier_rings (
    ring_number INT PRIMARY KEY,
    slug TEXT UNIQUE NOT NULL,
    name TEXT NOT NULL,
    seed TEXT NOT NULL,
    miasma_baseline NUMERIC NOT NULL DEFAULT 0.85,
    mana_baseline NUMERIC NOT NULL DEFAULT 100,
    ruin_density NUMERIC NOT NULL DEFAULT 0.5,
    pylons_active INT NOT NULL DEFAULT 0,
    pylons_required INT NOT NULL DEFAULT 2,
    status TEXT NOT NULL DEFAULT 'miasma_choked',
    metadata_json JSONB NOT NULL DEFAULT '{}',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS world_chronicle (
    id UUID PRIMARY KEY,
    zone_id UUID REFERENCES zones(id),
    event_type TEXT NOT NULL,
    title TEXT NOT NULL,
    narrative TEXT NOT NULL,
    actor_character_id UUID REFERENCES characters(id),
    metadata_json JSONB NOT NULL DEFAULT '{}',
    recorded_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_world_chronicle_type ON world_chronicle (event_type, recorded_at);

CREATE TABLE IF NOT EXISTS election_candidates (
    election_id UUID NOT NULL REFERENCES elections(id),
    character_id UUID NOT NULL REFERENCES characters(id),
    nominated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (election_id, character_id)
);

CREATE TABLE IF NOT EXISTS zone_armory (
    id UUID PRIMARY KEY,
    zone_id UUID NOT NULL REFERENCES zones(id),
    donor_character_id UUID NOT NULL REFERENCES characters(id),
    item_id TEXT NOT NULL,
    item_type TEXT NOT NULL,
    quality TEXT NOT NULL DEFAULT 'COMMON',
    defense_power NUMERIC NOT NULL DEFAULT 10,
    durability NUMERIC NOT NULL DEFAULT 100,
    minuteman_opt_in INT NOT NULL DEFAULT 0,
    donated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_zone_armory_zone ON zone_armory (zone_id);
