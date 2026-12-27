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

    public function __construct(private readonly string $gamedataDir)
    {
        $this->loadAll();
    }

    private function loadAll(): void
    {
        $materialsDoc = $this->readJson('materials.json');
        $this->materials = is_array($materialsDoc['materials'] ?? null) ? $materialsDoc['materials'] : [];

        $recipesDoc = $this->readJson('recipes.json');
        $this->qualityTiers = is_array($recipesDoc['quality_tiers'] ?? null) ? array_values($recipesDoc['quality_tiers']) : [];
        $this->parents = is_array($recipesDoc['parents'] ?? null) ? $recipesDoc['parents'] : [];
        $this->recipes = is_array($recipesDoc['recipes'] ?? null) ? $recipesDoc['recipes'] : [];

        $researchDoc = $this->readJson('research_materials.json');
        $this->qualityMultipliers = is_array($researchDoc['quality_multipliers'] ?? null) ? $researchDoc['quality_multipliers'] : [];
        $this->researchMaterials = is_array($researchDoc['research_materials'] ?? null) ? $researchDoc['research_materials'] : [];
        $this->deconstructionTables = is_array($researchDoc['deconstruction_drop_tables'] ?? null) ? $researchDoc['deconstruction_drop_tables'] : [];
        $this->passiveDropRelevance = is_array($researchDoc['passive_drop_relevance'] ?? null) ? $researchDoc['passive_drop_relevance'] : [];
        $this->experimentalTrialSpaces = is_array($researchDoc['experimental_trial_spaces'] ?? null) ? $researchDoc['experimental_trial_spaces'] : [];

        $buildingsDoc = $this->readJson('buildings.json');
        $this->buildings = is_array($buildingsDoc['buildings'] ?? null) ? $buildingsDoc['buildings'] : [];

        $speciesDoc = $this->readJson('species.json');
        $this->species = is_array($speciesDoc['species'] ?? null) ? $speciesDoc['species'] : [];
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
