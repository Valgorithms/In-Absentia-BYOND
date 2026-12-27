-- 001_init.sql: Core In Absentia relational schema (PostgreSQL 16; portable to SQLite via MigrationRunner)

CREATE TABLE IF NOT EXISTS accounts (
    id UUID PRIMARY KEY,
    email TEXT UNIQUE,
    password_hash TEXT,
    prestige INT NOT NULL DEFAULT 0,
    unlocked_species JSONB NOT NULL DEFAULT '["human","orc"]',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS zones (
    id UUID PRIMARY KEY,
    slug TEXT UNIQUE NOT NULL,
    name TEXT NOT NULL,
    prosperity NUMERIC NOT NULL DEFAULT 0,
    morale NUMERIC NOT NULL DEFAULT 100,
    mana_level NUMERIC NOT NULL DEFAULT 500,
    mana_capacity NUMERIC NOT NULL DEFAULT 1000,
    treasury_wu NUMERIC NOT NULL DEFAULT 0,
    tax_rate NUMERIC NOT NULL DEFAULT 0.05,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS buildings (
    id UUID PRIMARY KEY,
    zone_id UUID NOT NULL REFERENCES zones(id),
    type TEXT NOT NULL,
    name TEXT NOT NULL,
    condition TEXT NOT NULL DEFAULT 'functional',
    health NUMERIC NOT NULL DEFAULT 100,
    max_health NUMERIC NOT NULL DEFAULT 100,
    metadata JSONB NOT NULL DEFAULT '{}'
);

CREATE TABLE IF NOT EXISTS workstations (
    id UUID PRIMARY KEY,
    building_id UUID NOT NULL REFERENCES buildings(id),
    type TEXT NOT NULL,
    name TEXT NOT NULL,
    occupied_by UUID,
    contributor_slots INT NOT NULL DEFAULT 1,
    min_contributors INT NOT NULL DEFAULT 1,
    condition TEXT NOT NULL DEFAULT 'functional'
);

CREATE TABLE IF NOT EXISTS characters (
    id UUID PRIMARY KEY,
    account_id UUID NOT NULL REFERENCES accounts(id),
    name TEXT NOT NULL,
    species TEXT NOT NULL DEFAULT 'human',
    status TEXT NOT NULL DEFAULT 'alive',
    str INT NOT NULL,
    dex INT NOT NULL,
    con INT NOT NULL,
    int_ INT NOT NULL,
    wis INT NOT NULL,
    cha INT NOT NULL,
    current_stamina NUMERIC NOT NULL DEFAULT 100,
    max_stamina NUMERIC NOT NULL DEFAULT 100,
    stamina_regen_rate NUMERIC NOT NULL DEFAULT 0.5,
    wallet_wu NUMERIC NOT NULL DEFAULT 0,
    zone_id UUID REFERENCES zones(id),
    skillpoints_invested INT NOT NULL DEFAULT 0,
    retired_at TIMESTAMPTZ,
    died_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE TABLE IF NOT EXISTS character_knowledge (
    character_id UUID NOT NULL REFERENCES characters(id),
    knowledge_id TEXT NOT NULL,
    acquired_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    acquired_via TEXT NOT NULL,
    PRIMARY KEY (character_id, knowledge_id)
);

CREATE TABLE IF NOT EXISTS character_expertise (
    character_id UUID NOT NULL REFERENCES characters(id),
    discipline TEXT NOT NULL,
    level NUMERIC NOT NULL DEFAULT 0,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (character_id, discipline)
);

CREATE TABLE IF NOT EXISTS character_preloaded_knowledge (
    character_id UUID NOT NULL REFERENCES characters(id),
    knowledge_id TEXT NOT NULL,
    skillpoint_cost INT NOT NULL,
    PRIMARY KEY (character_id, knowledge_id)
);

CREATE TABLE IF NOT EXISTS character_variant_discoveries (
    character_id UUID NOT NULL REFERENCES characters(id),
    variant_id TEXT NOT NULL,
    discovered_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    discovered_via TEXT NOT NULL,
    PRIMARY KEY (character_id, variant_id)
);

CREATE TABLE IF NOT EXISTS character_research_discoveries (
    character_id UUID NOT NULL REFERENCES characters(id),
    research_material TEXT NOT NULL,
    source_activity TEXT NOT NULL,
    discovered_at TIMESTAMPTZ NOT NULL DEFAULT now(),
    PRIMARY KEY (character_id, research_material, source_activity)
);

CREATE TABLE IF NOT EXISTS inventory_items (
    id UUID PRIMARY KEY,
    owner_type TEXT NOT NULL,
    owner_id UUID NOT NULL,
    item_type TEXT NOT NULL,
    item_subtype TEXT,
    quality TEXT,
    quantity INT NOT NULL DEFAULT 1,
    reserved_by UUID,
    metadata JSONB NOT NULL DEFAULT '{}',
    created_at TIMESTAMPTZ NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS idx_inventory_owner ON inventory_items (owner_type, owner_id, item_type);
