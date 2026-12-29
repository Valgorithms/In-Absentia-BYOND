<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Ledger;

use InAbsentia\Sidecar\Bridge\TopicClient;
use InAbsentia\Sidecar\Database\Uuid;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Security\HttpException;
use InAbsentia\Sidecar\Security\Security;
use InAbsentia\Sidecar\Security\TokenService;
use PDO;

final class AccountService
{
    public const MIN_SKILLPOINTS_PER_CHARACTER = 5;
    public const BASE_PRESTIGE_PER_SKILLPOINT = 10;
    public const MIN_WU_FOR_RETIREMENT_REWARD = 120.0;

    public function __construct(
        private readonly PDO $pdo,
        private readonly TokenService $tokens,
        private readonly GameDataLoader $gamedata,
        private readonly string $gatewaySecret,
    ) {
    }

    /**
     * @return array{token: string, account: array<string, mixed>}
     */
    public function register(string $email, string $password, ?string $byondCkey = null, ?string $discordId = null): array
    {
        $email = strtolower(trim($email));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new HttpException(400, 'INVALID_EMAIL', 'Valid email address is required.');
        }
        if (strlen($password) < 8) {
            throw new HttpException(400, 'WEAK_PASSWORD', 'Password must be at least 8 characters.');
        }

        $normalizedCkey = $byondCkey !== null && trim($byondCkey) !== '' ? Security::normalizeByondCkey($byondCkey) : null;
        if ($discordId !== null && $discordId !== '' && !Security::isValidDiscordId($discordId)) {
            throw new HttpException(400, 'INVALID_DISCORD_ID', 'Discord ID must be a valid snowflake.');
        }

        $exists = $this->pdo->prepare('SELECT id FROM accounts WHERE email = :email');
        $exists->execute(['email' => $email]);
        if ($exists->fetch() !== false) {
            throw new HttpException(409, 'EMAIL_ALREADY_REGISTERED', 'An account with this email already exists.');
        }

        $accountId = Uuid::v4();
        $passwordHash = password_hash($password, PASSWORD_BCRYPT);

        $this->pdo->beginTransaction();
        try {
            $ins = $this->pdo->prepare(
                'INSERT INTO accounts (id, email, password_hash, discord_id, byond_ckey, prestige, unlocked_species)
                 VALUES (:id, :email, :hash, :discord_id, :byond_ckey, 0, :species)'
            );
            $ins->execute([
                'id' => $accountId,
                'email' => $email,
                'hash' => $passwordHash,
                'discord_id' => $discordId ?: null,
                'byond_ckey' => $normalizedCkey,
                'species' => json_encode(['human', 'orc'], JSON_THROW_ON_ERROR),
            ]);

            $this->initializeAccountLedger($accountId);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $account = $this->getAccount($accountId);

        return [
            'token' => $this->issueJwt($account),
            'account' => $account,
        ];
    }

    /**
     * @return array{token: string, account: array<string, mixed>}
     */
    public function login(string $email, string $password): array
    {
        $email = strtolower(trim($email));
        $stmt = $this->pdo->prepare('SELECT * FROM accounts WHERE email = :email');
        $stmt->execute(['email' => $email]);
        $row = $stmt->fetch();
        if ($row === false || !is_string($row['password_hash'] ?? null) || !password_verify($password, $row['password_hash'])) {
            throw new HttpException(401, 'INVALID_CREDENTIALS', 'Invalid email or password.');
        }

        $account = $this->formatAccountRow($row);

        return [
            'token' => $this->issueJwt($account),
            'account' => $account,
        ];
    }

    /**
     * @return array{token: string, account: array<string, mixed>}
     */
    public function refresh(string $accountId): array
    {
        $account = $this->getAccount($accountId);

        return [
            'token' => $this->issueJwt($account),
            'account' => $account,
        ];
    }

    /**
     * Trusted Discord Bot / Activity proxy exchange: verifies X-Gateway-Secret fail-closed,
     * auto-provisions a unified d:<snowflake> account if needed, and optionally links BYOND ckey.
     *
     * @return array{token: string, account: array<string, mixed>, created: bool}
     */
    public function discordExchange(
        string $providedGatewaySecret,
        string $discordId,
        ?string $byondCkey = null,
    ): array {
        if (!Security::tokensEqual($providedGatewaySecret, $this->gatewaySecret)) {
            throw new HttpException(401, 'UNAUTHORIZED_GATEWAY', 'Invalid or missing gateway secret.');
        }
        if (!Security::isValidDiscordId($discordId)) {
            throw new HttpException(400, 'INVALID_DISCORD_ID', 'Discord ID must be a valid snowflake.');
        }

        $normalizedCkey = $byondCkey !== null && trim($byondCkey) !== '' ? Security::normalizeByondCkey($byondCkey) : null;

        $stmt = $this->pdo->prepare('SELECT * FROM accounts WHERE discord_id = :did');
        $stmt->execute(['did' => $discordId]);
        $row = $stmt->fetch();
        $created = false;

        if ($row === false) {
            $accountId = Uuid::v4();
            $this->pdo->beginTransaction();
            try {
                $ins = $this->pdo->prepare(
                    'INSERT INTO accounts (id, email, password_hash, discord_id, byond_ckey, prestige, unlocked_species)
                     VALUES (:id, NULL, NULL, :discord_id, :byond_ckey, 0, :species)'
                );
                $ins->execute([
                    'id' => $accountId,
                    'discord_id' => $discordId,
                    'byond_ckey' => $normalizedCkey,
                    'species' => json_encode(['human', 'orc'], JSON_THROW_ON_ERROR),
                ]);
                $this->initializeAccountLedger($accountId);
                $this->pdo->commit();
                $created = true;
            } catch (\Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $e;
            }
            $account = $this->getAccount($accountId);
        } else {
            $accountId = (string) $row['id'];
            if ($normalizedCkey !== null && ($row['byond_ckey'] ?? null) !== $normalizedCkey) {
                $this->linkByondCkey($accountId, $normalizedCkey);
            }
            $account = $this->getAccount($accountId);
        }

        return [
            'token' => $this->issueJwt($account),
            'account' => $account,
            'created' => $created,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function linkByondCkey(string $accountId, string $rawCkey): array
    {
        $ckey = Security::normalizeByondCkey($rawCkey);
        if ($ckey === '' || strlen($ckey) > 32) {
            throw new HttpException(400, 'INVALID_BYOND_CKEY', 'BYOND ckey must be 1-32 alphanumeric characters.');
        }

        $check = $this->pdo->prepare('SELECT id FROM accounts WHERE byond_ckey = :ckey AND id != :id');
        $check->execute(['ckey' => $ckey, 'id' => $accountId]);
        if ($check->fetch() !== false) {
            throw new HttpException(409, 'BYOND_CKEY_TAKEN', 'This BYOND ckey is already linked to another account.');
        }

        $upd = $this->pdo->prepare('UPDATE accounts SET byond_ckey = :ckey WHERE id = :id');
        $upd->execute(['ckey' => $ckey, 'id' => $accountId]);

        return $this->getAccount($accountId);
    }

    /**
     * @param list<string> $scopes
     * @return array<string, mixed>
     */
    public function createApiKey(string $accountId, string $name, array $scopes = ['read', 'write']): array
    {
        $name = trim($name);
        if ($name === '' || strlen($name) > 64) {
            throw new HttpException(400, 'INVALID_KEY_NAME', 'API key name must be 1-64 characters.');
        }
        $allowedScopes = ['read', 'write'];
        $cleanScopes = array_values(array_intersect($scopes, $allowedScopes));
        if ($cleanScopes === []) {
            $cleanScopes = ['read'];
        }

        $generated = Security::generateApiKey();
        $keyId = Uuid::v4();

        $ins = $this->pdo->prepare(
            'INSERT INTO api_keys (id, account_id, name, key_prefix, key_hash, scopes)
             VALUES (:id, :account_id, :name, :prefix, :hash, :scopes)'
        );
        $ins->execute([
            'id' => $keyId,
            'account_id' => $accountId,
            'name' => $name,
            'prefix' => $generated['prefix'],
            'hash' => $generated['hash'],
            'scopes' => json_encode($cleanScopes, JSON_THROW_ON_ERROR),
        ]);

        return [
            'id' => $keyId,
            'name' => $name,
            'key_prefix' => $generated['prefix'],
            'api_key' => $generated['raw'],
            'scopes' => $cleanScopes,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listApiKeys(string $accountId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, name, key_prefix, scopes, revoked_at, last_used_at, created_at
             FROM api_keys WHERE account_id = :account_id ORDER BY created_at DESC'
        );
        $stmt->execute(['account_id' => $accountId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'key_prefix' => $row['key_prefix'],
                'scopes' => json_decode((string) $row['scopes'], true) ?: [],
                'revoked_at' => $row['revoked_at'],
                'last_used_at' => $row['last_used_at'],
                'created_at' => $row['created_at'],
            ];
        }

        return $out;
    }

    public function revokeApiKey(string $accountId, string $keyId): void
    {
        $upd = $this->pdo->prepare(
            'UPDATE api_keys SET revoked_at = :now WHERE id = :id AND account_id = :account_id AND revoked_at IS NULL'
        );
        $upd->execute([
            'now' => gmdate('c'),
            'id' => $keyId,
            'account_id' => $accountId,
        ]);
        if ($upd->rowCount() === 0) {
            throw new HttpException(404, 'API_KEY_NOT_FOUND', 'API key not found or already revoked.');
        }
    }

    /**
     * Authenticate an X-API-Key header and return auth context (fail-closed).
     *
     * @return array{account_id: string, scopes: list<string>, auth_type: string, discord_id: ?string, byond_ckey: ?string}|null
     */
    public function authenticateApiKey(string $rawKey): ?array
    {
        if (trim($rawKey) === '') {
            return null;
        }
        $hash = Security::hashApiKey($rawKey);
        $stmt = $this->pdo->prepare(
            'SELECT k.id, k.account_id, k.scopes, k.revoked_at, a.discord_id, a.byond_ckey
             FROM api_keys k
             JOIN accounts a ON a.id = k.account_id
             WHERE k.key_hash = :hash'
        );
        $stmt->execute(['hash' => $hash]);
        $row = $stmt->fetch();
        if ($row === false || $row['revoked_at'] !== null) {
            return null;
        }

        $upd = $this->pdo->prepare('UPDATE api_keys SET last_used_at = :now WHERE id = :id');
        $upd->execute(['now' => gmdate('c'), 'id' => $row['id']]);

        return [
            'account_id' => (string) $row['account_id'],
            'scopes' => json_decode((string) $row['scopes'], true) ?: ['read'],
            'auth_type' => 'api_key',
            'discord_id' => $row['discord_id'] !== null ? (string) $row['discord_id'] : null,
            'byond_ckey' => $row['byond_ckey'] !== null ? (string) $row['byond_ckey'] : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getAccount(string $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM accounts WHERE id = :id');
        $stmt->execute(['id' => $accountId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'ACCOUNT_NOT_FOUND', 'Account not found.');
        }

        return $this->formatAccountRow($row);
    }

    /**
     * @return array<string, mixed>
     */
    public function getSkillpoints(string $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM account_skillpoints WHERE account_id = :id');
        $stmt->execute(['id' => $accountId]);
        $sp = $stmt->fetch();
        if ($sp === false) {
            $this->initializeAccountLedger($accountId);
            $sp = ['banked' => 0, 'invested' => 0, 'lifetime_earned' => 0];
        }

        $living = $this->countLivingCharacters($accountId);

        return [
            'banked' => (int) $sp['banked'],
            'invested' => (int) $sp['invested'],
            'lifetime_earned' => (int) $sp['lifetime_earned'],
            'minimum_per_character' => self::MIN_SKILLPOINTS_PER_CHARACTER,
            'living_characters' => $living,
            'can_create_free' => $living === 0,
        ];
    }

    public function grantSkillpoints(string $accountId, int $amount): array
    {
        if ($amount <= 0) {
            throw new HttpException(400, 'INVALID_AMOUNT', 'Skillpoint grant must be positive.');
        }

        $upd = $this->pdo->prepare(
            'UPDATE account_skillpoints
             SET banked = banked + :amt, lifetime_earned = lifetime_earned + :amt2
             WHERE account_id = :id'
        );
        $upd->execute(['amt' => $amount, 'amt2' => $amount, 'id' => $accountId]);

        return $this->getSkillpoints($accountId);
    }

    /**
     * @return array{entries: list<array<string, mixed>>}
     */
    public function getKnowledgeLibrary(string $accountId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT knowledge_id, first_acquired_at, first_acquired_by
             FROM account_knowledge_library WHERE account_id = :id ORDER BY knowledge_id ASC'
        );
        $stmt->execute(['id' => $accountId]);

        $entries = [];
        foreach ($stmt->fetchAll() as $row) {
            $kid = (string) $row['knowledge_id'];
            $entries[] = [
                'id' => $kid,
                'tier' => $this->gamedata->tierForKnowledge($kid),
                'skillpoint_cost' => $this->gamedata->skillpointCostForKnowledge($kid),
                'discipline' => $this->gamedata->disciplineForKnowledge($kid),
                'first_acquired_at' => $row['first_acquired_at'],
                'first_acquired_by' => $row['first_acquired_by'],
            ];
        }

        return ['entries' => $entries];
    }

    public function addKnowledgeToAccountLibrary(string $accountId, string $knowledgeId, ?string $characterId = null): void
    {
        $check = $this->pdo->prepare(
            'SELECT 1 FROM account_knowledge_library WHERE account_id = :aid AND knowledge_id = :kid'
        );
        $check->execute(['aid' => $accountId, 'kid' => $knowledgeId]);
        if ($check->fetchColumn() !== false) {
            return;
        }

        $ins = $this->pdo->prepare(
            'INSERT INTO account_knowledge_library (account_id, knowledge_id, first_acquired_by)
             VALUES (:aid, :kid, :cid)'
        );
        $ins->execute([
            'aid' => $accountId,
            'kid' => $knowledgeId,
            'cid' => $characterId,
        ]);
    }

    /**
     * Create a new character with:
     * - Free first character (0 skillpoints required when living_characters == 0)
     * - Minimum spend >= 5 SP for additional living characters
     * - Pre-loaded Knowledge strictly drawn from Account Knowledge Library
     * - Continuous Expertise ALWAYS starts at 0.0
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createCharacter(string $accountId, array $input): array
    {
        $account = $this->getAccount($accountId);
        $name = trim((string) ($input['name'] ?? ''));
        if ($name === '' || strlen($name) > 48) {
            throw new HttpException(400, 'INVALID_CHARACTER_NAME', 'Character name must be 1-48 characters.');
        }

        $speciesId = (string) ($input['species'] ?? 'human');
        $speciesDef = $this->gamedata->speciesById($speciesId);
        if ($speciesDef === null) {
            throw new HttpException(400, 'UNKNOWN_SPECIES', "Unknown species: {$speciesId}");
        }

        $unlocked = $account['unlocked_species'];
        if (!($speciesDef['unlocked_by_default'] ?? false) && !in_array($speciesId, $unlocked, true)) {
            throw new HttpException(403, 'SPECIES_LOCKED', "Species '{$speciesId}' is not unlocked for this account.");
        }

        $stats = is_array($input['base_stats'] ?? null) ? $input['base_stats'] : [];
        $str = (int) ($stats['str'] ?? 10);
        $dex = (int) ($stats['dex'] ?? 10);
        $con = (int) ($stats['con'] ?? 10);
        $int = (int) ($stats['int'] ?? 10);
        $wis = (int) ($stats['wis'] ?? 10);
        $cha = (int) ($stats['cha'] ?? 10);

        foreach (['str' => $str, 'dex' => $dex, 'con' => $con, 'int' => $int, 'wis' => $wis, 'cha' => $cha] as $statName => $val) {
            if ($val < 5 || $val > 18) {
                throw new HttpException(400, 'INVALID_BASE_STATS', "Stat {$statName} must be between 5 and 18.");
            }
        }
        if (($str + $dex + $con + $int + $wis + $cha) > 66) {
            throw new HttpException(400, 'STAT_BUDGET_EXCEEDED', 'Total base stat points cannot exceed 66.');
        }

        $preloaded = is_array($input['preloaded_knowledge'] ?? null)
            ? array_values(array_unique(array_map('strval', $input['preloaded_knowledge'])))
            : [];

        $library = $this->getKnowledgeLibrary($accountId);
        $libraryIds = array_column($library['entries'], 'id');

        $totalSpCost = (int) ($speciesDef['skillpoint_cost'] ?? 0);
        $preloadedCosts = [];
        foreach ($preloaded as $kid) {
            if (!in_array($kid, $libraryIds, true)) {
                throw new HttpException(422, 'KNOWLEDGE_NOT_IN_LIBRARY', "Knowledge '{$kid}' is not in the account Knowledge Library.");
            }
            $cost = $this->gamedata->skillpointCostForKnowledge($kid);
            $preloadedCosts[$kid] = $cost;
            $totalSpCost += $cost;
        }

        $sp = $this->getSkillpoints($accountId);
        if (!$sp['can_create_free'] && $totalSpCost < self::MIN_SKILLPOINTS_PER_CHARACTER) {
            throw new HttpException(
                422,
                'INSUFFICIENT_SKILLPOINTS',
                sprintf('Character creation requires minimum %d skillpoints when another character is living.', self::MIN_SKILLPOINTS_PER_CHARACTER)
            );
        }
        if ($totalSpCost > $sp['banked']) {
            throw new HttpException(
                422,
                'INSUFFICIENT_SKILLPOINTS',
                sprintf('Required %d skillpoints exceeds banked %d.', $totalSpCost, $sp['banked'])
            );
        }

        $zoneId = isset($input['starting_zone']) && is_string($input['starting_zone']) && $input['starting_zone'] !== ''
            ? $this->resolveZoneId($input['starting_zone'])
            : $this->defaultZoneId();

        $attunedEchoId = null;
        if (!empty($input['attuned_echo_id']) && is_string($input['attuned_echo_id'])) {
            $echoStmt = $this->pdo->prepare('SELECT id FROM soul_echoes WHERE id = :eid AND account_id = :aid');
            $echoStmt->execute(['eid' => $input['attuned_echo_id'], 'aid' => $accountId]);
            if ($echoStmt->fetchColumn() === false) {
                throw new HttpException(404, 'SOUL_ECHO_NOT_FOUND', 'Attuned Soul Echo not found for this account.');
            }
            $attunedEchoId = $input['attuned_echo_id'];
        }

        $maxStamina = (float) ($speciesDef['base_stamina_pool'] ?? 100);
        $regenRate = round(0.5 * (float) ($speciesDef['stamina_regen_multiplier'] ?? 1.0), 4);
        $characterId = Uuid::v4();

        $this->pdo->beginTransaction();
        try {
            if ($totalSpCost > 0) {
                $updSp = $this->pdo->prepare(
                    'UPDATE account_skillpoints SET banked = banked - :cost, invested = invested + :cost2 WHERE account_id = :aid'
                );
                $updSp->execute(['cost' => $totalSpCost, 'cost2' => $totalSpCost, 'aid' => $accountId]);
            }

            $insChar = $this->pdo->prepare(
                'INSERT INTO characters
                 (id, account_id, name, species, status, str, dex, con, int_, wis, cha,
                  current_stamina, max_stamina, stamina_regen_rate, wallet_wu, wu_earned_total, zone_id, skillpoints_invested, attuned_echo_id, life_stage)
                 VALUES (:id, :aid, :name, :species, :status, :str, :dex, :con, :int_, :wis, :cha,
                  :cur_stam, :max_stam, :regen, 0, 0, :zone_id, :sp_inv, :echo_id, :life_stage)'
            );
            $insChar->execute([
                'id' => $characterId,
                'aid' => $accountId,
                'name' => $name,
                'species' => $speciesId,
                'status' => 'alive',
                'str' => $str,
                'dex' => $dex,
                'con' => $con,
                'int_' => $int,
                'wis' => $wis,
                'cha' => $cha,
                'cur_stam' => $maxStamina,
                'max_stam' => $maxStamina,
                'regen' => $regenRate,
                'zone_id' => $zoneId,
                'sp_inv' => $totalSpCost,
                'echo_id' => $attunedEchoId,
                'life_stage' => 'YOUTH',
            ]);

            $starterKnowledge = is_array($speciesDef['starter_knowledge'] ?? null) ? $speciesDef['starter_knowledge'] : [];
            foreach ($starterKnowledge as $kid) {
                $this->grantCharacterKnowledge((string) $kid, $characterId, 'STARTER', $accountId);
            }
            foreach ($preloadedCosts as $kid => $cost) {
                $this->grantCharacterKnowledge($kid, $characterId, 'LEGACY', $accountId);
                $insPre = $this->pdo->prepare(
                    'INSERT INTO character_preloaded_knowledge (character_id, knowledge_id, skillpoint_cost)
                     VALUES (:cid, :kid, :cost)'
                );
                $insPre->execute(['cid' => $characterId, 'kid' => $kid, 'cost' => $cost]);
            }

            // Initialize continuous expertise at 0.0 across primary disciplines
            foreach (['smithing', 'masonry', 'arcanism'] as $disc) {
                $insExp = $this->pdo->prepare(
                    'INSERT INTO character_expertise (character_id, discipline, level) VALUES (:cid, :disc, 0.0)'
                );
                $insExp->execute(['cid' => $characterId, 'disc' => $disc]);
            }

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $this->getCharacter($characterId);
    }

    /**
     * Voluntary retirement or character death:
     * - Refunds invested Skillpoints back to banked pool
     * - Grants earned Skillpoints + Prestige based on accumulated expertise & knowledge
     * - Archives all character Knowledge into the Account Knowledge Library
     *
     * @return array<string, mixed>
     */
    public function retireOrKillCharacter(
        string $characterId,
        string $mode = 'retired',
        ?string $actorAccountId = null,
    ): array {
        if (!in_array($mode, ['retired', 'dead'], true)) {
            throw new HttpException(400, 'INVALID_TERMINATION_MODE', 'Mode must be retired or dead.');
        }

        $char = $this->getCharacterRaw($characterId);
        if ($actorAccountId !== null && (string) $char['account_id'] !== $actorAccountId) {
            throw new HttpException(403, 'FORBIDDEN', 'You do not own this character.');
        }
        if ((string) $char['status'] !== 'alive') {
            throw new HttpException(409, 'CHARACTER_NOT_ALIVE', 'Character is already retired or dead.');
        }

        $accountId = (string) $char['account_id'];
        $investedSp = (int) $char['skillpoints_invested'];
        $wuEarned = (float) ($char['wu_earned_total'] ?? 0.0);

        $expStmt = $this->pdo->prepare('SELECT SUM(level) FROM character_expertise WHERE character_id = :cid');
        $expStmt->execute(['cid' => $characterId]);
        $totalExpertise = (float) ($expStmt->fetchColumn() ?: 0.0);

        $knowStmt = $this->pdo->prepare('SELECT knowledge_id FROM character_knowledge WHERE character_id = :cid');
        $knowStmt->execute(['cid' => $characterId]);
        $knownIds = array_map(static fn (array $r): string => (string) $r['knowledge_id'], $knowStmt->fetchAll());

        // Anti-exploit gate: require >= 120 lifetime WU earned before retirement grants prestige/bonus SP.
        // 0-work / low-work retirement refunds invested SP only (0 prestige, 0 bonus SP).
        $prestigeEarned = 0;
        $earnedSp = 0;
        if ($wuEarned >= self::MIN_WU_FOR_RETIREMENT_REWARD) {
            $nonStarterKnowledge = max(0, count($knownIds) - 3);
            $prestigeEarned = (int) floor($wuEarned / 4.0) + (int) floor($totalExpertise) + ($nonStarterKnowledge * 15);

            $accountRow = $this->getAccount($accountId);
            $spBefore = $this->getSkillpoints($accountId);
            $newLifetimePrestige = (int) $accountRow['prestige'] + $prestigeEarned;
            $targetLifetimeSp = (int) floor(sqrt($newLifetimePrestige / 25.0));
            $earnedSp = max(0, $targetLifetimeSp - (int) $spBefore['lifetime_earned']);
        }

        $now = gmdate('c');
        $this->pdo->beginTransaction();
        try {
            $timeCol = $mode === 'retired' ? 'retired_at' : 'died_at';
            $updChar = $this->pdo->prepare(
                "UPDATE characters SET status = :status, {$timeCol} = :ts WHERE id = :cid"
            );
            $updChar->execute(['status' => $mode, 'ts' => $now, 'cid' => $characterId]);

            foreach ($knownIds as $kid) {
                $this->addKnowledgeToAccountLibrary($accountId, $kid, $characterId);
            }

            $updSp = $this->pdo->prepare(
                'UPDATE account_skillpoints
                 SET banked = banked + :refund + :earned,
                     invested = CASE WHEN invested >= :refund2 THEN invested - :refund3 ELSE 0 END,
                     lifetime_earned = lifetime_earned + :earned2
                 WHERE account_id = :aid'
            );
            $updSp->execute([
                'refund' => $investedSp,
                'earned' => $earnedSp,
                'refund2' => $investedSp,
                'refund3' => $investedSp,
                'earned2' => $earnedSp,
                'aid' => $accountId,
            ]);

            $updAcc = $this->pdo->prepare('UPDATE accounts SET prestige = prestige + :p WHERE id = :aid');
            $updAcc->execute(['p' => $prestigeEarned, 'aid' => $accountId]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'character_id' => $characterId,
            'status' => $mode,
            'wu_earned_total' => round($wuEarned, 6),
            'skillpoints_refunded' => $investedSp,
            'skillpoints_earned' => $earnedSp,
            'prestige_earned' => $prestigeEarned,
            'knowledge_archived' => $knownIds,
            'skillpoints' => $this->getSkillpoints($accountId),
        ];
    }

    /**
     * Unlock a deed-based or secret species for an account (idempotent).
     *
     * @return array<string, mixed>
     */
    public function unlockSpecies(string $accountId, string $speciesId): array
    {
        $account = $this->getAccount($accountId);
        $unlocked = $account['unlocked_species'];
        if (!in_array($speciesId, $unlocked, true)) {
            $unlocked[] = $speciesId;
            $upd = $this->pdo->prepare('UPDATE accounts SET unlocked_species = :sp WHERE id = :aid');
            $upd->execute([
                'sp' => json_encode(array_values($unlocked), JSON_THROW_ON_ERROR),
                'aid' => $accountId,
            ]);
        }

        return $this->getAccount($accountId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listCharacters(string $accountId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM characters WHERE account_id = :aid ORDER BY created_at DESC');
        $stmt->execute(['aid' => $accountId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = $this->formatCharacterRow($row);
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function getCharacter(string $characterId): array
    {
        return $this->formatCharacterRow($this->getCharacterRaw($characterId));
    }

    /**
     * @return array<string, mixed>
     */
    public function getCharacterRaw(string $characterId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM characters WHERE id = :id');
        $stmt->execute(['id' => $characterId]);
        $row = $stmt->fetch();
        if ($row === false) {
            throw new HttpException(404, 'CHARACTER_NOT_FOUND', 'Character not found.');
        }

        return $row;
    }

    public function assertCharacterOwnedBy(string $characterId, string $accountId): array
    {
        $row = $this->getCharacterRaw($characterId);
        if ((string) $row['account_id'] !== $accountId) {
            throw new HttpException(403, 'FORBIDDEN', 'Character does not belong to this account.');
        }

        return $row;
    }

    /**
     * @return array<string, mixed>
     */
    public function getCharacterStats(string $characterId): array
    {
        $row = $this->getCharacterRaw($characterId);
        $species = $this->gamedata->speciesById((string) $row['species']) ?? [];
        $mods = is_array($species['stat_modifiers'] ?? null) ? $species['stat_modifiers'] : [];

        $base = [
            'str' => (int) $row['str'],
            'dex' => (int) $row['dex'],
            'con' => (int) $row['con'],
            'int' => (int) $row['int_'],
            'wis' => (int) $row['wis'],
            'cha' => (int) $row['cha'],
        ];
        $effective = [];
        foreach ($base as $k => $v) {
            $effective[$k] = round($v * (float) ($mods[$k] ?? 1.0), 2);
        }

        return [
            'character_id' => $characterId,
            'species' => $row['species'],
            'base_stats' => $base,
            'effective_stats' => $effective,
            'carry_capacity' => round($effective['str'] * 15.0 * (float) ($species['carry_capacity_multiplier'] ?? 1.0), 2),
            'stamina' => [
                'current' => (float) $row['current_stamina'],
                'max' => (float) $row['max_stamina'],
                'regen_rate' => (float) $row['stamina_regen_rate'],
            ],
        ];
    }

    /**
     * @return array<string, float>
     */
    public function getCharacterExpertise(string $characterId): array
    {
        $this->getCharacterRaw($characterId);
        $stmt = $this->pdo->prepare('SELECT discipline, level FROM character_expertise WHERE character_id = :cid');
        $stmt->execute(['cid' => $characterId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(string) $row['discipline']] = (float) $row['level'];
        }

        return $out;
    }

    public function addCharacterExpertise(string $characterId, string $discipline, float $delta): void
    {
        if ($delta <= 0.0) {
            return;
        }
        $check = $this->pdo->prepare(
            'SELECT level FROM character_expertise WHERE character_id = :cid AND discipline = :disc'
        );
        $check->execute(['cid' => $characterId, 'disc' => $discipline]);
        $existing = $check->fetchColumn();
        if ($existing === false) {
            $ins = $this->pdo->prepare(
                'INSERT INTO character_expertise (character_id, discipline, level) VALUES (:cid, :disc, :lvl)'
            );
            $ins->execute(['cid' => $characterId, 'disc' => $discipline, 'lvl' => $delta]);
        } else {
            $upd = $this->pdo->prepare(
                'UPDATE character_expertise SET level = level + :delta, updated_at = :now
                 WHERE character_id = :cid AND discipline = :disc'
            );
            $upd->execute(['delta' => $delta, 'now' => gmdate('c'), 'cid' => $characterId, 'disc' => $discipline]);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getCharacterKnowledge(string $characterId): array
    {
        $this->getCharacterRaw($characterId);
        $stmt = $this->pdo->prepare(
            'SELECT knowledge_id, acquired_at, acquired_via FROM character_knowledge WHERE character_id = :cid ORDER BY knowledge_id ASC'
        );
        $stmt->execute(['cid' => $characterId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'id' => (string) $row['knowledge_id'],
                'acquired_at' => $row['acquired_at'],
                'acquired_via' => $row['acquired_via'],
            ];
        }

        return $out;
    }

    public function grantCharacterKnowledge(string $knowledgeId, string $characterId, string $via, ?string $accountId = null): void
    {
        $check = $this->pdo->prepare(
            'SELECT 1 FROM character_knowledge WHERE character_id = :cid AND knowledge_id = :kid'
        );
        $check->execute(['cid' => $characterId, 'kid' => $knowledgeId]);
        if ($check->fetchColumn() === false) {
            $ins = $this->pdo->prepare(
                'INSERT INTO character_knowledge (character_id, knowledge_id, acquired_via)
                 VALUES (:cid, :kid, :via)'
            );
            $ins->execute(['cid' => $characterId, 'kid' => $knowledgeId, 'via' => $via]);
        }

        if ($accountId === null) {
            $char = $this->getCharacterRaw($characterId);
            $accountId = (string) $char['account_id'];
        }
        $this->addKnowledgeToAccountLibrary($accountId, $knowledgeId, $characterId);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getCharacterInventory(string $characterId, ?string $typeFilter = null): array
    {
        $this->getCharacterRaw($characterId);
        $sql = 'SELECT * FROM inventory_items WHERE owner_type = :ot AND owner_id = :oid';
        $params = ['ot' => 'character', 'oid' => $characterId];
        if ($typeFilter !== null && $typeFilter !== '') {
            $sql .= ' AND item_type = :itype';
            $params['itype'] = $typeFilter;
        }
        $sql .= ' ORDER BY created_at DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $items = [];
        foreach ($stmt->fetchAll() as $row) {
            $items[] = [
                'id' => $row['id'],
                'item_type' => $row['item_type'],
                'item_subtype' => $row['item_subtype'],
                'quality' => $row['quality'],
                'quantity' => (int) $row['quantity'],
                'reserved_by' => $row['reserved_by'],
                'metadata' => json_decode((string) $row['metadata'], true) ?: [],
                'created_at' => $row['created_at'],
            ];
        }

        return $items;
    }

    /**
     * Helper to seed/grant physical items into character inventory (from craft completions, drops, tests).
     *
     * @param array<string, mixed> $metadata
     */
    public function addInventoryItem(
        string $ownerType,
        string $ownerId,
        string $itemType,
        int $quantity = 1,
        ?string $itemSubtype = null,
        ?string $quality = null,
        array $metadata = [],
    ): string {
        $id = Uuid::v4();
        $ins = $this->pdo->prepare(
            'INSERT INTO inventory_items (id, owner_type, owner_id, item_type, item_subtype, quality, quantity, metadata)
             VALUES (:id, :ot, :oid, :it, :ist, :q, :qty, :meta)'
        );
        $ins->execute([
            'id' => $id,
            'ot' => $ownerType,
            'oid' => $ownerId,
            'it' => $itemType,
            'ist' => $itemSubtype,
            'q' => $quality,
            'qty' => $quantity,
            'meta' => json_encode($metadata, JSON_THROW_ON_ERROR),
        ]);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    public function getCharacterWallet(string $characterId): array
    {
        $char = $this->getCharacterRaw($characterId);
        $stmt = $this->pdo->prepare(
            'SELECT * FROM wu_transactions
             WHERE (from_type = :ct1 AND from_id = :cid1) OR (to_type = :ct2 AND to_id = :cid2)
             ORDER BY timestamp DESC LIMIT 25'
        );
        $stmt->execute([
            'ct1' => 'CHARACTER',
            'cid1' => $characterId,
            'ct2' => 'CHARACTER',
            'cid2' => $characterId,
        ]);

        $recent = [];
        foreach ($stmt->fetchAll() as $row) {
            $recent[] = [
                'id' => $row['id'],
                'timestamp' => $row['timestamp'],
                'from_type' => $row['from_type'],
                'from_id' => $row['from_id'],
                'to_type' => $row['to_type'],
                'to_id' => $row['to_id'],
                'amount' => (float) $row['amount'],
                'reason' => $row['reason'],
                'contract_id' => $row['contract_id'],
            ];
        }

        return [
            'character_id' => $characterId,
            'balance_wu' => round((float) $char['wallet_wu'], 6),
            'recent_transactions' => $recent,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getResearchJournal(string $characterId, ?string $knowledgeId = null): array
    {
        $this->getCharacterRaw($characterId);
        $sql = 'SELECT * FROM research_trials WHERE character_id = :cid';
        $params = ['cid' => $characterId];
        if ($knowledgeId !== null && $knowledgeId !== '') {
            $sql .= ' AND target_knowledge = :tk';
            $params['tk'] = $knowledgeId;
        }
        $sql .= ' ORDER BY created_at DESC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[] = [
                'trial_id' => $row['id'],
                'contract_id' => $row['contract_id'],
                'target_knowledge' => $row['target_knowledge'],
                'parameters' => json_decode((string) $row['parameters_json'], true) ?: [],
                'materials_consumed' => json_decode((string) $row['materials_consumed_json'], true) ?: [],
                'research_materials_produced' => json_decode((string) $row['materials_produced_json'], true) ?: [],
                'observations' => json_decode((string) $row['observations_json'], true) ?: [],
                'created_at' => $row['created_at'],
            ];
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getResearchDiscoveries(string $characterId): array
    {
        $this->getCharacterRaw($characterId);
        $stmt = $this->pdo->prepare(
            'SELECT research_material, source_activity, discovered_at
             FROM character_research_discoveries WHERE character_id = :cid ORDER BY discovered_at DESC'
        );
        $stmt->execute(['cid' => $characterId]);

        return $stmt->fetchAll();
    }

    /**
     * Combined variant discoveries + research material source discoveries for a character.
     *
     * @return array<string, mixed>
     */
    public function getCharacterDiscoveries(string $characterId): array
    {
        $this->getCharacterRaw($characterId);
        $vStmt = $this->pdo->prepare(
            'SELECT variant_id, discovered_via, discovered_at
             FROM character_variant_discoveries WHERE character_id = :cid ORDER BY discovered_at DESC'
        );
        $vStmt->execute(['cid' => $characterId]);

        return [
            'character_id' => $characterId,
            'variant_discoveries' => $vStmt->fetchAll(),
            'research_discoveries' => $this->getResearchDiscoveries($characterId),
        ];
    }

    public function recordVariantDiscovery(string $characterId, string $variantId, string $via = 'RESEARCH_CLUE'): void
    {
        $check = $this->pdo->prepare(
            'SELECT 1 FROM character_variant_discoveries WHERE character_id = :cid AND variant_id = :vid'
        );
        $check->execute(['cid' => $characterId, 'vid' => $variantId]);
        if ($check->fetchColumn() !== false) {
            return;
        }
        $ins = $this->pdo->prepare(
            'INSERT INTO character_variant_discoveries (character_id, variant_id, discovered_via)
             VALUES (:cid, :vid, :via)'
        );
        $ins->execute(['cid' => $characterId, 'vid' => $variantId, 'via' => $via]);
    }

    /**
     * Consume a food or apothecary item from consumables.json, forwarding ia_consume_item to BYOND
     * and recording an active non-lethal buff row + audit trail entry.
     *
     * @return array<string, mixed>
     */
    public function consumeItem(
        string $accountId,
        string $characterId,
        string $consumableId,
        int $quantity = 1,
        ?TopicClient $topicClient = null,
        ?AuditService $audit = null,
    ): array {
        $char = $this->assertCharacterOwnedBy($characterId, $accountId);
        if ((string) $char['status'] !== 'alive') {
            throw new HttpException(422, 'CHARACTER_NOT_ALIVE', 'Only living characters can consume items.');
        }

        $def = $this->gamedata->consumable($consumableId);
        if ($def === null) {
            throw new HttpException(404, 'UNKNOWN_CONSUMABLE', "Unknown consumable: {$consumableId}");
        }

        $remote = $topicClient !== null
            ? $topicClient->consumeItem($characterId, $consumableId, max(1, $quantity), $characterId)
            : [];

        $buffId = Uuid::v4();
        $duration = max(60, (int) ($def['duration_sec'] ?? 1200));
        $expiresAt = gmdate('c', time() + $duration);

        $ins = $this->pdo->prepare(
            'INSERT INTO consumable_buffs
             (id, character_id, consumable_id, stamina_regen_mult, efficiency_bonus, miasma_resist, discipline_bonus, expires_at)
             VALUES (:id, :cid, :cons, :srm, :eff, :mr, :db, :exp)'
        );
        $ins->execute([
            'id' => $buffId,
            'cid' => $characterId,
            'cons' => $consumableId,
            'srm' => (float) ($def['stamina_regen_mult'] ?? 1.0),
            'eff' => (float) ($def['efficiency_bonus'] ?? 0.0),
            'mr' => (float) ($def['miasma_resist'] ?? 0.0),
            'db' => json_encode($def['discipline_bonus'] ?? [], JSON_THROW_ON_ERROR),
            'exp' => $expiresAt,
        ]);

        $buff = [
            'id' => $buffId,
            'character_id' => $characterId,
            'consumable_id' => $consumableId,
            'name' => (string) ($def['name'] ?? $consumableId),
            'stamina_regen_mult' => (float) ($def['stamina_regen_mult'] ?? 1.0),
            'efficiency_bonus' => (float) ($def['efficiency_bonus'] ?? 0.0),
            'miasma_resist' => (float) ($def['miasma_resist'] ?? 0.0),
            'discipline_bonus' => $def['discipline_bonus'] ?? [],
            'expires_at' => $expiresAt,
        ];

        $audit?->record($accountId, $characterId, 'character', $characterId, 'character.consume', null, $buff);

        return [
            'character_id' => $characterId,
            'consumable_id' => $consumableId,
            'buff' => $buff,
            'byond' => $remote,
        ];
    }

    /**
     * Transfer a living character across regions (e.g. ironhaven -> ashen_frontier), forwarding
     * ia_region_transfer to BYOND and recording the region_transfers journal + audit entry.
     *
     * @return array<string, mixed>
     */
    public function transferRegion(
        string $accountId,
        string $characterId,
        string $targetRegion,
        ?TopicClient $topicClient = null,
        ?AuditService $audit = null,
    ): array {
        $char = $this->assertCharacterOwnedBy($characterId, $accountId);
        if ((string) $char['status'] !== 'alive') {
            throw new HttpException(422, 'CHARACTER_NOT_ALIVE', 'Only living characters can transfer regions.');
        }
        $regionDef = $this->gamedata->region($targetRegion);
        if ($regionDef === null) {
            throw new HttpException(404, 'UNKNOWN_REGION', "Unknown region: {$targetRegion}");
        }

        $fromRegion = 'ironhaven';
        if (!empty($char['zone_id'])) {
            $zStmt = $this->pdo->prepare('SELECT slug FROM zones WHERE id = :id');
            $zStmt->execute(['id' => $char['zone_id']]);
            $slug = $zStmt->fetchColumn();
            if (is_string($slug) && $slug !== '') {
                $fromRegion = $slug;
            }
        }

        $remote = $topicClient !== null
            ? $topicClient->regionTransfer($characterId, $targetRegion, $characterId)
            : [];

        $transferId = (string) ($remote['transfer_id'] ?? Uuid::v4());
        $ins = $this->pdo->prepare(
            'INSERT INTO region_transfers (id, character_id, from_region, to_region, status, payload_json)
             VALUES (:id, :cid, :fr, :tr, :st, :pl)'
        );
        $ins->execute([
            'id' => $transferId,
            'cid' => $characterId,
            'fr' => $fromRegion,
            'tr' => $targetRegion,
            'st' => (string) ($remote['status'] ?? 'completed'),
            'pl' => json_encode($remote, JSON_THROW_ON_ERROR),
        ]);

        $record = [
            'transfer_id' => $transferId,
            'character_id' => $characterId,
            'from_region' => $fromRegion,
            'target_region' => $targetRegion,
            'status' => (string) ($remote['status'] ?? 'completed'),
            'region' => $regionDef,
        ];

        $audit?->record(
            $accountId,
            $characterId,
            'character',
            $characterId,
            'character.region_transfer',
            ['region' => $fromRegion],
            ['region' => $targetRegion, 'transfer_id' => $transferId]
        );

        return $record;
    }

    private function initializeAccountLedger(string $accountId): void
    {
        $insSp = $this->pdo->prepare(
            'INSERT INTO account_skillpoints (account_id, banked, invested, lifetime_earned) VALUES (:aid, 0, 0, 0)'
        );
        $insSp->execute(['aid' => $accountId]);

        // Seed starter knowledge variants into the Account Knowledge Library
        foreach ($this->gamedata->recipes() as $recipeId => $recipe) {
            if (!empty($recipe['starter_knowledge'])) {
                $this->addKnowledgeToAccountLibrary($accountId, (string) $recipeId, null);
            }
        }
    }

    private function countLivingCharacters(string $accountId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM characters WHERE account_id = :aid AND status = :st');
        $stmt->execute(['aid' => $accountId, 'st' => 'alive']);

        return (int) $stmt->fetchColumn();
    }

    private function resolveZoneId(string $idOrSlug): string
    {
        $stmt = $this->pdo->prepare('SELECT id FROM zones WHERE id = :v OR slug = :v2 LIMIT 1');
        $stmt->execute(['v' => $idOrSlug, 'v2' => $idOrSlug]);
        $found = $stmt->fetchColumn();
        if ($found === false) {
            throw new HttpException(404, 'ZONE_NOT_FOUND', "Zone not found: {$idOrSlug}");
        }

        return (string) $found;
    }

    private function defaultZoneId(): ?string
    {
        $stmt = $this->pdo->query('SELECT id FROM zones ORDER BY slug ASC LIMIT 1');
        $found = $stmt !== false ? $stmt->fetchColumn() : false;

        return $found !== false ? (string) $found : null;
    }

    /**
     * @param array<string, mixed> $account
     */
    private function issueJwt(array $account): string
    {
        return $this->tokens->createToken([
            'sub' => $account['id'],
            'account_id' => $account['id'],
            'discord_id' => $account['discord_id'],
            'byond_ckey' => $account['byond_ckey'],
            'scopes' => ['read', 'write'],
        ]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatAccountRow(array $row): array
    {
        $discordId = $row['discord_id'] !== null ? (string) $row['discord_id'] : null;

        return [
            'id' => (string) $row['id'],
            'email' => $row['email'] !== null ? (string) $row['email'] : null,
            'discord_id' => $discordId,
            'discord_key' => $discordId !== null ? 'd:' . $discordId : null,
            'byond_ckey' => $row['byond_ckey'] !== null ? (string) $row['byond_ckey'] : null,
            'prestige' => (int) ($row['prestige'] ?? 0),
            'unlocked_species' => json_decode((string) ($row['unlocked_species'] ?? '["human","orc"]'), true) ?: ['human', 'orc'],
            'created_at' => $row['created_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatCharacterRow(array $row): array
    {
        return [
            'id' => (string) $row['id'],
            'account_id' => (string) $row['account_id'],
            'name' => (string) $row['name'],
            'species' => (string) $row['species'],
            'status' => (string) $row['status'],
            'base_stats' => [
                'str' => (int) $row['str'],
                'dex' => (int) $row['dex'],
                'con' => (int) $row['con'],
                'int' => (int) $row['int_'],
                'wis' => (int) $row['wis'],
                'cha' => (int) $row['cha'],
            ],
            'stamina' => [
                'current' => (float) $row['current_stamina'],
                'max' => (float) $row['max_stamina'],
                'regen_rate' => (float) $row['stamina_regen_rate'],
            ],
            'wallet_wu' => round((float) $row['wallet_wu'], 6),
            'wu_earned_total' => round((float) ($row['wu_earned_total'] ?? 0.0), 6),
            'zone_id' => $row['zone_id'] !== null ? (string) $row['zone_id'] : null,
            'skillpoints_invested' => (int) $row['skillpoints_invested'],
            'attuned_echo_id' => isset($row['attuned_echo_id']) && $row['attuned_echo_id'] !== null ? (string) $row['attuned_echo_id'] : null,
            'life_stage' => (string) ($row['life_stage'] ?? 'YOUTH'),
            'created_at' => $row['created_at'],
        ];
    }
}
