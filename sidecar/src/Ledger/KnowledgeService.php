<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Ledger;

use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Security\HttpException;

final class KnowledgeService
{
    public function __construct(
        private readonly GameDataLoader $gamedata,
        private readonly AccountService $accounts,
    ) {
    }

    /**
     * Browse all parent Knowledge domains and their recipe variants (redacting undiscovered secret variants!).
     *
     * @param array<string, true> $discoveredSecrets
     * @return array{knowledge: list<array<string, mixed>>, recipes: array<string, array<string, mixed>>, redacted_secret_count: int}
     */
    public function listKnowledge(?string $characterId = null, array $discoveredSecrets = []): array
    {
        $knownSet = $this->characterKnownSet($characterId);
        $inventoryCounts = $this->characterResearchMaterialCounts($characterId);

        $list = [];
        $redactedCount = 0;
        foreach ($this->gamedata->parents() as $parentId => $parent) {
            $list[] = $this->formatParentKnowledge((string) $parentId, $parent, $knownSet, $inventoryCounts, $discoveredSecrets, $redactedCount);
        }

        $publicRecipes = [];
        foreach ($this->gamedata->recipes() as $rid => $recipe) {
            $isSecret = ($recipe['visibility'] ?? 'public') === 'secret';
            if ($isSecret && !isset($knownSet[(string) $rid]) && !$this->gamedata->isSecretDiscovered((string) $rid, 'recipe', $discoveredSecrets)) {
                continue;
            }
            $publicRecipes[(string) $rid] = $recipe;
        }

        return [
            'knowledge' => $list,
            'recipes' => $publicRecipes,
            'redacted_secret_count' => $redactedCount,
        ];
    }

    /**
     * Inspect a parent Knowledge (e.g., `iron_sword`) or specific recipe variant (e.g., `iron_sword:folded`).
     *
     * @param array<string, true> $discoveredSecrets
     * @return array<string, mixed>
     */
    public function getKnowledge(string $id, ?string $characterId = null, array $discoveredSecrets = []): array
    {
        $knownSet = $this->characterKnownSet($characterId);
        $inventoryCounts = $this->characterResearchMaterialCounts($characterId);

        $parent = $this->gamedata->parent($id);
        if ($parent !== null) {
            $redacted = 0;

            return $this->formatParentKnowledge($id, $parent, $knownSet, $inventoryCounts, $discoveredSecrets, $redacted);
        }

        $recipe = $this->gamedata->recipe($id);
        if ($recipe !== null) {
            $isSecret = ($recipe['visibility'] ?? 'public') === 'secret';
            if ($isSecret && !isset($knownSet[$id]) && !$this->gamedata->isSecretDiscovered($id, 'recipe', $discoveredSecrets)) {
                throw new HttpException(404, 'KNOWLEDGE_NOT_FOUND', "Knowledge not found: {$id}");
            }

            return $this->formatVariant($id, $recipe, $knownSet, $inventoryCounts);
        }

        throw new HttpException(404, 'KNOWLEDGE_NOT_FOUND', "Knowledge not found: {$id}");
    }

    /**
     * Return all three research paths (deconstruction, experimental, passive) for a knowledge variant.
     *
     * @return array<string, mixed>
     */
    public function getResearchPaths(string $knowledgeId, ?string $characterId = null): array
    {
        $recipe = $this->gamedata->recipe($knowledgeId);
        $trialSpace = $this->gamedata->experimentalTrialSpace($knowledgeId);
        if ($recipe === null && $trialSpace === null) {
            throw new HttpException(404, 'KNOWLEDGE_NOT_FOUND', "Knowledge not found: {$knowledgeId}");
        }

        $discipline = (string) ($recipe['discipline'] ?? ($trialSpace['discipline'] ?? 'smithing'));
        $parentId = (string) ($recipe['parent_knowledge'] ?? $knowledgeId);
        $deconTable = $this->gamedata->deconstructionTable($knowledgeId);

        $knownSet = $this->characterKnownSet($characterId);
        $expertiseMap = $characterId !== null ? $this->accounts->getCharacterExpertise($characterId) : [];
        $charExp = (float) ($expertiseMap[$discipline] ?? 0.0);

        $experimental = [
            'available' => false,
            'reason' => 'No experimental trial space defined for this knowledge.',
        ];
        if ($trialSpace !== null) {
            $minExp = (float) ($trialSpace['min_expertise'] ?? 0.0);
            $prereqs = is_array($trialSpace['prerequisite_knowledge'] ?? null) ? $trialSpace['prerequisite_knowledge'] : [];
            $missingPrereqs = [];
            foreach ($prereqs as $p) {
                if (!isset($knownSet[(string) $p])) {
                    $missingPrereqs[] = (string) $p;
                }
            }
            $expMet = $characterId === null || $charExp >= $minExp;
            $prereqMet = $characterId === null || $missingPrereqs === [];

            if ($expMet && $prereqMet) {
                $experimental = [
                    'available' => true,
                    'equipment_required' => (string) ($trialSpace['required_workstation'] ?? 'analysis_bench'),
                    'trial_materials' => $trialSpace['trial_materials'] ?? [],
                    'parameter_options' => $trialSpace['parameter_options'] ?? [],
                    'effort_per_trial' => (int) ($trialSpace['effort_per_trial'] ?? 25),
                ];
            } else {
                $experimental = [
                    'available' => false,
                    'reason' => 'Missing prerequisite data or expertise.',
                    'min_expertise' => $minExp,
                    'current_expertise' => $charExp,
                    'missing_prerequisites' => $missingPrereqs,
                    'hint' => "Build foundational {$discipline} expertise and complete prerequisite techniques.",
                ];
            }
        }

        return [
            'knowledge_id' => $knowledgeId,
            'discipline' => $discipline,
            'paths' => [
                'deconstruction' => [
                    'available' => $deconTable !== null,
                    'item_type' => $parentId . ' (any variant)',
                    'effort_per_cycle' => $deconTable['effort_per_cycle'] ?? null,
                    'equipment_required' => $deconTable['required_workstation'] ?? 'analysis_bench',
                ],
                'experimental' => $experimental,
                'passive' => [
                    'description' => "Small chance of research material drops during {$discipline} contracts.",
                    'possible_drops' => array_map(
                        static fn (array $d): string => (string) $d['research_material_id'],
                        $this->gamedata->passiveDropsForDiscipline($discipline)
                    ),
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $parent
     * @param array<string, true> $knownSet
     * @param array<string, int> $inventoryCounts
     * @param array<string, true> $discoveredSecrets
     * @return array<string, mixed>
     */
    private function formatParentKnowledge(
        string $parentId,
        array $parent,
        array $knownSet,
        array $inventoryCounts,
        array $discoveredSecrets,
        int &$redactedCount,
    ): array {
        $variants = [];
        foreach (($parent['variants'] ?? []) as $variantId) {
            $vid = (string) $variantId;
            $recipe = $this->gamedata->recipe($vid);
            if ($recipe === null) {
                continue;
            }
            $isSecret = ($recipe['visibility'] ?? 'public') === 'secret';
            if ($isSecret && !isset($knownSet[$vid]) && !$this->gamedata->isSecretDiscovered($vid, 'recipe', $discoveredSecrets)) {
                $redactedCount++;
                $variants[] = [
                    'id' => '???',
                    'discovered' => false,
                    'known' => false,
                    'secret' => true,
                ];
                continue;
            }
            $variants[] = $this->formatVariant($vid, $recipe, $knownSet, $inventoryCounts);
        }

        return [
            'id' => $parentId,
            'display_name' => (string) ($parent['name'] ?? $parentId),
            'discipline' => (string) ($parent['discipline'] ?? 'general'),
            'description' => (string) ($parent['description'] ?? ''),
            'variants' => $variants,
        ];
    }

    /**
     * @param array<string, mixed> $recipe
     * @param array<string, true> $knownSet
     * @param array<string, int> $inventoryCounts
     * @return array<string, mixed>
     */
    private function formatVariant(string $variantId, array $recipe, array $knownSet, array $inventoryCounts): array
    {
        $reqs = [];
        foreach (($recipe['research_materials_needed'] ?? []) as $matId => $need) {
            $reqs[(string) $matId] = [
                'have' => $inventoryCounts[(string) $matId] ?? 0,
                'need' => (int) $need,
            ];
        }

        return [
            'id' => $variantId,
            'parent_knowledge' => (string) ($recipe['parent_knowledge'] ?? ''),
            'display_name' => (string) ($recipe['name'] ?? $variantId),
            'discipline' => (string) ($recipe['discipline'] ?? 'general'),
            'contract_type' => (string) ($recipe['contract_type'] ?? 'CRAFT'),
            'commitment_category' => (string) ($recipe['commitment_category'] ?? 'PHYSICAL_LABOR'),
            'discovered' => true,
            'known' => isset($knownSet[$variantId]),
            'tier' => (int) ($recipe['tier'] ?? 1),
            'skillpoint_cost' => (int) ($recipe['skillpoint_cost'] ?? 1),
            'quality_ceiling' => (string) ($recipe['quality_ceiling'] ?? 'COMMON'),
            'difficulty' => (float) ($recipe['difficulty'] ?? 10),
            'effort_base' => (float) ($recipe['base_effort'] ?? 80),
            'materials' => $recipe['materials'] ?? [],
            'stat_mins' => $recipe['stat_mins'] ?? [],
            'infrastructure' => $recipe['infrastructure'] ?? [],
            'completion_requirements' => [
                'research_materials' => $reqs,
            ],
        ];
    }

    /** @return array<string, true> */
    private function characterKnownSet(?string $characterId): array
    {
        if ($characterId === null || $characterId === '') {
            return [];
        }
        $known = [];
        foreach ($this->accounts->getCharacterKnowledge($characterId) as $row) {
            $known[(string) $row['id']] = true;
        }

        return $known;
    }

    /** @return array<string, int> */
    private function characterResearchMaterialCounts(?string $characterId): array
    {
        if ($characterId === null || $characterId === '') {
            return [];
        }
        $counts = [];
        foreach ($this->accounts->getCharacterInventory($characterId, 'research_material') as $item) {
            $sub = (string) ($item['item_subtype'] ?? '');
            if ($sub !== '') {
                $counts[$sub] = ($counts[$sub] ?? 0) + (int) $item['quantity'];
            }
        }

        return $counts;
    }
}
