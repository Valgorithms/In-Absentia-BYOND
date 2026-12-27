-- 003_phases_2_to_6.sql: Audit log with before/after snapshots, region transfers,
-- consumable buffs, artificed items, and Phase 2-6 query indexes.

CREATE TABLE IF NOT EXISTS audit_events (
    id UUID PRIMARY KEY,
    account_id UUID REFERENCES accounts(id),
    character_id UUID REFERENCES characters(id),
    entity_type TEXT NOT NULL,
    entity_id TEXT NOT NULL,
    event_type TEXT NOT NULL,
    before_json JSONB,
    after_json JSONB,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_audit_events_account ON audit_events (account_id, created_at);
CREATE INDEX IF NOT EXISTS idx_audit_events_char ON audit_events (character_id, created_at);
CREATE INDEX IF NOT EXISTS idx_audit_events_entity ON audit_events (entity_type, entity_id);

CREATE TABLE IF NOT EXISTS region_transfers (
    id UUID PRIMARY KEY,
    character_id UUID NOT NULL REFERENCES characters(id),
    from_region TEXT NOT NULL,
    to_region TEXT NOT NULL,
    status TEXT NOT NULL DEFAULT 'completed',
    payload_json JSONB NOT NULL DEFAULT '{}',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_region_transfers_char ON region_transfers (character_id, created_at);

CREATE TABLE IF NOT EXISTS consumable_buffs (
    id UUID PRIMARY KEY,
    character_id UUID NOT NULL REFERENCES characters(id),
    consumable_id TEXT NOT NULL,
    stamina_regen_mult NUMERIC NOT NULL DEFAULT 1.0,
    efficiency_bonus NUMERIC NOT NULL DEFAULT 0.0,
    miasma_resist NUMERIC NOT NULL DEFAULT 0.0,
    discipline_bonus TEXT,
    expires_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_consumable_buffs_char ON consumable_buffs (character_id, expires_at);

CREATE TABLE IF NOT EXISTS artificed_items (
    id UUID PRIMARY KEY,
    item_id TEXT NOT NULL,
    character_id UUID NOT NULL REFERENCES characters(id),
    rune_id TEXT NOT NULL,
    mana_allocated NUMERIC NOT NULL DEFAULT 0,
    max_mana_capacity NUMERIC NOT NULL DEFAULT 0,
    instability NUMERIC NOT NULL DEFAULT 0,
    status TEXT NOT NULL DEFAULT 'bound',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_artificed_items_char ON artificed_items (character_id, item_id);
CREATE INDEX IF NOT EXISTS idx_raids_zone_status ON raids (zone_id, status);
