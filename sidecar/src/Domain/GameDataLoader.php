<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Domain;

use RuntimeException;

final class GameDataLoader
{
    /** @var array<string, array<string, mixed>> */
    private array $materials = [];
    /** @var list<string> */
    private array $qualityTiers = [];
    /** @var array<string, array<string, mixed>> */
    private array $parents = [];
    /** @var array<string, array<string, mixed>> */
    private array $recipes = [];
    /** @var array<string, float> */
    private array $qualityMultipliers = [];
    /** @var array<string, array<string, mixed>> */
    private array $researchMaterials = [];
    /** @var array<string, array<string, mixed>> */
    private array $deconstructionTables = [];
    /** @var array<string, list<array<string, mixed>>> */
    private array $passiveDropRelevance = [];
    /** @var array<string, array<string, mixed>> */
    private array $experimentalTrialSpaces = [];
    /** @var array<string, array<string, mixed>> */
    private array $buildings = [];
    /** @var array<string, array<string, mixed>> */
    private array $species = [];
    /** @var array<string, array<string, mixed>> */
    private array $consumables = [];
    /** @var array<string, array<string, mixed>> */
    private array $housingTiers = [];
    /** @var array<string, array<string, mixed>> */
    private array $runes = [];
    /** @var array<string, mixed> */
    private array $instabilityThresholds = [];
    /** @var array<string, mixed> */
    private array $raidsDoc = [];
    /** @var array<string, mixed> */
    private array $governanceDoc = [];
    /** @var array<string, array<string, mixed>> */
    private array $regions = [];
    /** @var array<string, array<string, mixed>> */
    private array $rawCatalogs = [];

    public function __construct(private readonly string $gamedataDir)
    {
        $this->loadAll();
    }

    private function loadAll(): void
    {
        $materialsDoc = $this->readJson('materials.json');
        $this->rawCatalogs['materials'] = $materialsDoc;
        $this->materials = is_array($materialsDoc['materials'] ?? null) ? $materialsDoc['materials'] : [];

        $recipesDoc = $this->readJson('recipes.json');
        $this->rawCatalogs['recipes'] = $recipesDoc;
        $this->qualityTiers = is_array($recipesDoc['quality_tiers'] ?? null) ? array_values($recipesDoc['quality_tiers']) : [];
        $this->parents = is_array($recipesDoc['parents'] ?? null) ? $recipesDoc['parents'] : [];
        $this->recipes = is_array($recipesDoc['recipes'] ?? null) ? $recipesDoc['recipes'] : [];

        $researchDoc = $this->readJson('research_materials.json');
        $this->rawCatalogs['research-materials'] = $researchDoc;
        $this->qualityMultipliers = is_array($researchDoc['quality_multipliers'] ?? null) ? $researchDoc['quality_multipliers'] : [];
        $this->researchMaterials = is_array($researchDoc['research_materials'] ?? null) ? $researchDoc['research_materials'] : [];
        $this->deconstructionTables = is_array($researchDoc['deconstruction_drop_tables'] ?? null) ? $researchDoc['deconstruction_drop_tables'] : [];
        $this->passiveDropRelevance = is_array($researchDoc['passive_drop_relevance'] ?? null) ? $researchDoc['passive_drop_relevance'] : [];
        $this->experimentalTrialSpaces = is_array($researchDoc['experimental_trial_spaces'] ?? null) ? $researchDoc['experimental_trial_spaces'] : [];

        $buildingsDoc = $this->readJson('buildings.json');
        $this->rawCatalogs['buildings'] = $buildingsDoc;
        $this->buildings = is_array($buildingsDoc['buildings'] ?? null) ? $buildingsDoc['buildings'] : [];

        $speciesDoc = $this->readJson('species.json');
        $this->rawCatalogs['species'] = $speciesDoc;
        $this->species = is_array($speciesDoc['species'] ?? null) ? $speciesDoc['species'] : [];

        $consumablesDoc = $this->readJson('consumables.json');
        $this->rawCatalogs['consumables'] = $consumablesDoc;
        $this->consumables = is_array($consumablesDoc['consumables'] ?? null) ? $consumablesDoc['consumables'] : [];
        $this->housingTiers = is_array($consumablesDoc['housing_tiers'] ?? null) ? $consumablesDoc['housing_tiers'] : [];

        $runesDoc = $this->readJson('runes.json');
        $this->rawCatalogs['runes'] = $runesDoc;
        $this->runes = is_array($runesDoc['runes'] ?? null) ? $runesDoc['runes'] : [];
        $this->instabilityThresholds = is_array($runesDoc['instability_thresholds'] ?? null) ? $runesDoc['instability_thresholds'] : [];

        $raidsDoc = $this->readJson('raids.json');
        $this->rawCatalogs['raids'] = $raidsDoc;
        $this->raidsDoc = $raidsDoc;

        $governanceDoc = $this->readJson('governance.json');
        $this->rawCatalogs['governance'] = $governanceDoc;
        $this->governanceDoc = $governanceDoc;

        $regionsDoc = $this->readJson('regions.json');
        $this->rawCatalogs['regions'] = $regionsDoc;
        $this->regions = is_array($regionsDoc['regions'] ?? null) ? $regionsDoc['regions'] : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(string $filename): array
    {
        $path = rtrim($this->gamedataDir, '/\\') . DIRECTORY_SEPARATOR . $filename;
        if (!is_file($path)) {
            throw new RuntimeException("Missing gamedata file: {$path}");
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("Unable to read gamedata file: {$path}");
        }
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) {
            throw new RuntimeException("Gamedata file is not a JSON object: {$path}");
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function catalog(string $slug): ?array
    {
        $normalized = str_replace('_', '-', strtolower(trim($slug)));

        return $this->rawCatalogs[$normalized] ?? null;
    }

    /** @return list<string> */
    public function catalogNames(): array
    {
        return array_keys($this->rawCatalogs);
    }

    /** @return array<string, array<string, mixed>> */
    public function materials(): array
    {
        return $this->materials;
    }

    /** @return array<string, mixed>|null */
    public function material(string $id): ?array
    {
        return $this->materials[$id] ?? null;
    }

    /** @return list<string> */
    public function qualityTiers(): array
    {
        return $this->qualityTiers;
    }

    /** @return array<string, array<string, mixed>> */
    public function parents(): array
    {
        return $this->parents;
    }

    /** @return array<string, mixed>|null */
    public function parent(string $id): ?array
    {
        return $this->parents[$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function recipes(): array
    {
        return $this->recipes;
    }

    /** @return array<string, mixed>|null */
    public function recipe(string $id): ?array
    {
        return $this->recipes[$id] ?? null;
    }

    /** @return array<string, float> */
    public function qualityMultipliers(): array
    {
        return $this->qualityMultipliers;
    }

    /** @return array<string, array<string, mixed>> */
    public function researchMaterials(): array
    {
        return $this->researchMaterials;
    }

    /** @return array<string, mixed>|null */
    public function deconstructionTable(string $variantId): ?array
    {
        return $this->deconstructionTables[$variantId] ?? null;
    }

    /** @return list<array<string, mixed>> */
    public function passiveDropsForDiscipline(string $discipline): array
    {
        return $this->passiveDropRelevance[$discipline] ?? [];
    }

    /** @return array<string, mixed>|null */
    public function experimentalTrialSpace(string $knowledgeId): ?array
    {
        return $this->experimentalTrialSpaces[$knowledgeId] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function buildings(): array
    {
        return $this->buildings;
    }

    /** @return array<string, mixed>|null */
    public function building(string $id): ?array
    {
        return $this->buildings[$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function species(): array
    {
        return $this->species;
    }

    /** @return array<string, mixed>|null */
    public function speciesById(string $id): ?array
    {
        return $this->species[$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function consumables(): array
    {
        return $this->consumables;
    }

    /** @return array<string, mixed>|null */
    public function consumable(string $id): ?array
    {
        return $this->consumables[$id] ?? null;
    }

    /** @return array<string, array<string, mixed>> */
    public function housingTiers(): array
    {
        return $this->housingTiers;
    }

    /** @return array<string, array<string, mixed>> */
    public function runes(): array
    {
        return $this->runes;
    }

    /** @return array<string, mixed>|null */
    public function rune(string $id): ?array
    {
        return $this->runes[$id] ?? null;
    }

    /** @return array<string, mixed> */
    public function instabilityThresholds(): array
    {
        return $this->instabilityThresholds;
    }

    /** @return array<string, mixed> */
    public function raidsConfig(): array
    {
        return $this->raidsDoc;
    }

    /** @return array<string, mixed> */
    public function governanceConfig(): array
    {
        return $this->governanceDoc;
    }

    /** @return array<string, array<string, mixed>> */
    public function regions(): array
    {
        return $this->regions;
    }

    /** @return array<string, mixed>|null */
    public function region(string $id): ?array
    {
        return $this->regions[$id] ?? null;
    }

    public function skillpointCostForKnowledge(string $knowledgeId): int
    {
        $recipe = $this->recipes[$knowledgeId] ?? null;
        if ($recipe === null) {
            return 1;
        }

        return max(1, (int) ($recipe['skillpoint_cost'] ?? 1));
    }

    public function tierForKnowledge(string $knowledgeId): int
    {
        $recipe = $this->recipes[$knowledgeId] ?? null;
        if ($recipe === null) {
            return 1;
        }

        return max(1, (int) ($recipe['tier'] ?? 1));
    }

    public function disciplineForKnowledge(string $knowledgeId): string
    {
        $recipe = $this->recipes[$knowledgeId] ?? null;
        if ($recipe === null) {
            return 'general';
        }

        return (string) ($recipe['discipline'] ?? 'general');
    }
}
