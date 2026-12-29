<?php

declare(strict_types=1);

namespace InAbsentia\Sidecar\Api;

use InAbsentia\Sidecar\Bridge\TopicClient;
use InAbsentia\Sidecar\Bridge\TopicException;
use InAbsentia\Sidecar\Bridge\WorldEventReceiver;
use InAbsentia\Sidecar\Database\Uuid;
use InAbsentia\Sidecar\Domain\GameDataLoader;
use InAbsentia\Sidecar\Ledger\AccountService;
use InAbsentia\Sidecar\Ledger\AuditService;
use InAbsentia\Sidecar\Ledger\ContractService;
use InAbsentia\Sidecar\Ledger\DiscoveryAndNationService;
use InAbsentia\Sidecar\Ledger\EconomyService;
use InAbsentia\Sidecar\Ledger\GovernanceService;
use InAbsentia\Sidecar\Ledger\KnowledgeService;
use InAbsentia\Sidecar\Ledger\WorldService;
use InAbsentia\Sidecar\Realtime\WebSocketHub;
use InAbsentia\Sidecar\Security\HttpException;
use InAbsentia\Sidecar\Security\RateLimiter;
use InAbsentia\Sidecar\Security\Security;
use InAbsentia\Sidecar\Security\TokenService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use React\EventLoop\Loop;
use React\Http\Message\Response;
use React\Stream\ThroughStream;

final class GatewayApp
{
    private Router $router;

    public function __construct(
        private readonly AccountService $accounts,
        private readonly EconomyService $economy,
        private readonly GovernanceService $governance,
        private readonly ContractService $contracts,
        private readonly KnowledgeService $knowledge,
        private readonly WorldService $world,
        private readonly WorldEventReceiver $worldEvents,
        private readonly TokenService $tokens,
        private readonly GameDataLoader $gamedata,
        private readonly WebSocketHub $wsHub,
        private readonly RateLimiter $rateLimiter = new RateLimiter(),
        private readonly ?TopicClient $topicClient = null,
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?AuditService $audit = null,
        private readonly string $gatewaySecret = '',
        private readonly ?DiscoveryAndNationService $nation = null,
    ) {
        $this->router = new Router();
        $this->registerRoutes();
    }

    public function router(): Router
    {
        return $this->router;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        $path = $request->getUri()->getPath();

        // Internal BYOND webhook endpoint (authenticated by X-Webhook-Signature / X-Webhook-Token)
        if ($path === '/internal/world-events') {
            if ($method !== 'POST') {
                return $this->json(405, ['error' => 'METHOD_NOT_ALLOWED', 'detail' => 'Use POST.']);
            }
            try {
                $res = $this->worldEvents->handleRequest($request);

                return $this->json(200, $res);
            } catch (HttpException $e) {
                return $this->json($e->statusCode, $e->toPayload());
            } catch (\Throwable $e) {
                $this->logger->error('Webhook failure: ' . $e->getMessage());

                return $this->json(500, ['error' => 'INTERNAL_ERROR', 'detail' => 'Unexpected webhook processing error.']);
            }
        }

        $match = $this->router->match($method, $path);
        if (!$match['matched']) {
            if (isset($match['allowedMethods'])) {
                return $this->json(
                    405,
                    ['error' => 'METHOD_NOT_ALLOWED', 'detail' => 'HTTP method not allowed on this route.'],
                    ['Allow' => implode(', ', $match['allowedMethods'])]
                );
            }

            return $this->json(404, ['error' => 'NOT_FOUND', 'detail' => "No route matches {$method} {$path}."]);
        }

        $route = $match['route'];
        $params = $match['params'] ?? [];

        try {
            $auth = null;
            if ($route['auth']) {
                $auth = $this->authenticate($request);
                if ($auth === null) {
                    throw new HttpException(401, 'UNAUTHORIZED', 'Valid Bearer JWT or X-API-Key is required.');
                }
                if ($route['writeScope'] && !in_array('write', $auth['scopes'], true)) {
                    throw new HttpException(403, 'INSUFFICIENT_SCOPE', 'This endpoint requires write scope.');
                }
                if (!$this->rateLimiter->allow('account:' . $auth['account_id'])) {
                    throw new HttpException(429, 'RATE_LIMITED', 'Per-account rate limit exceeded.');
                }
            }

            $handler = $route['handler'];
            $result = $handler($request, $params, $auth);
            if ($result instanceof ResponseInterface) {
                return $result;
            }

            $status = is_array($result) && isset($result['_status']) ? (int) $result['_status'] : 200;
            if (is_array($result)) {
                unset($result['_status']);
            }

            return $this->json($status, is_array($result) ? $result : ['data' => $result]);
        } catch (HttpException $e) {
            return $this->json($e->statusCode, $e->toPayload());
        } catch (TopicException $e) {
            $this->logger->warning("BYOND Topic error [{$e->errorCode}]: {$e->getMessage()}");

            return $this->json($e->httpStatus, ['error' => strtoupper($e->errorCode), 'detail' => $e->getMessage()]);
        } catch (\Throwable $e) {
            $this->logger->error("Gateway unhandled error: {$e->getMessage()}");

            return $this->json(500, ['error' => 'INTERNAL_ERROR', 'detail' => 'Unexpected internal server error.']);
        }
    }

    private function registerRoutes(): void
    {
        $r = $this->router;

        // Health
        $r->add('GET', '/api/v1/health', function (): array {
            return [
                'ok' => true,
                'service' => 'in-absentia-gateway',
                'gamedata' => [
                    'materials' => count($this->gamedata->materials()),
                    'recipes' => count($this->gamedata->recipes()),
                    'buildings' => count($this->gamedata->buildings()),
                    'species' => count($this->gamedata->species()),
                    'consumables' => count($this->gamedata->consumables()),
                    'runes' => count($this->gamedata->runes()),
                    'regions' => count($this->gamedata->regions()),
                ],
                'byond_circuit_open' => $this->topicClient?->isCircuitOpen() ?? false,
                'realtime_subscribers' => $this->wsHub->subscriberCount(),
            ];
        }, requiresAuth: false);

        // Shared GameData Catalogs (all 12 JSON files — strictly secret-redacted per authenticated account!)
        $r->add('GET', '/api/v1/gamedata/{catalog}', function (ServerRequestInterface $req, array $p, array $auth): array {
            $discovered = $this->nation?->getDiscoveredSecretMap($auth['account_id']) ?? [];
            $redacted = $this->gamedata->catalogRedacted($p['catalog'], $discovered);
            if ($redacted === null) {
                throw new HttpException(
                    404,
                    'UNKNOWN_CATALOG',
                    'Unknown gamedata catalog. Allowed: ' . implode(', ', $this->gamedata->catalogNames())
                );
            }

            return [
                'catalog' => str_replace('_', '-', strtolower($p['catalog'])),
                'data' => $redacted['data'],
                'redacted_secret_count' => $redacted['redacted_secret_count'],
                'redacted_placeholder' => $redacted['redacted_placeholder'],
            ];
        }, requiresAuth: true);

        // Auth
        $r->add('POST', '/api/v1/auth/register', function (ServerRequestInterface $req): array {
            $b = $this->readJsonBody($req);
            $res = $this->accounts->register(
                (string) ($b['email'] ?? ''),
                (string) ($b['password'] ?? ''),
                isset($b['byond_ckey']) ? (string) $b['byond_ckey'] : null,
                isset($b['discord_id']) ? (string) $b['discord_id'] : null,
            );
            $res['_status'] = 201;

            return $res;
        }, requiresAuth: false);

        $r->add('POST', '/api/v1/auth/login', function (ServerRequestInterface $req): array {
            $b = $this->readJsonBody($req);

            return $this->accounts->login((string) ($b['email'] ?? ''), (string) ($b['password'] ?? ''));
        }, requiresAuth: false);

        $r->add('POST', '/api/v1/auth/refresh', function (ServerRequestInterface $req, array $p, array $auth): array {
            return $this->accounts->refresh($auth['account_id']);
        }, requiresAuth: true, requiresWriteScope: false);

        $r->add('POST', '/api/v1/auth/discord-exchange', function (ServerRequestInterface $req): array {
            $b = $this->readJsonBody($req);
            $secret = $req->getHeaderLine('X-Gateway-Secret');

            return $this->accounts->discordExchange(
                $secret,
                (string) ($b['discord_id'] ?? ''),
                isset($b['byond_ckey']) ? (string) $b['byond_ckey'] : null,
            );
        }, requiresAuth: false);

        $r->add('POST', '/api/v1/auth/link-byond', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);

            return [
                'account' => $this->accounts->linkByondCkey($auth['account_id'], (string) ($b['byond_ckey'] ?? '')),
            ];
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/auth/api-keys', function (ServerRequestInterface $req, array $p, array $auth): array {
            return ['api_keys' => $this->accounts->listApiKeys($auth['account_id'])];
        }, requiresAuth: true, requiresWriteScope: false);

        $r->add('POST', '/api/v1/auth/api-keys', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $scopes = is_array($b['scopes'] ?? null) ? array_map('strval', $b['scopes']) : ['read', 'write'];
            $res = $this->accounts->createApiKey($auth['account_id'], (string) ($b['name'] ?? ''), $scopes);
            $res['_status'] = 201;

            return $res;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('DELETE', '/api/v1/auth/api-keys/{id}', function (ServerRequestInterface $req, array $p, array $auth): array {
            $this->accounts->revokeApiKey($auth['account_id'], $p['id']);

            return ['ok' => true, 'revoked_id' => $p['id']];
        }, requiresAuth: true, requiresWriteScope: true);

        // Account
        $r->add('GET', '/api/v1/account', function (ServerRequestInterface $req, array $p, array $auth): array {
            return [
                'account' => $this->accounts->getAccount($auth['account_id']),
                'skillpoints' => $this->accounts->getSkillpoints($auth['account_id']),
            ];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/account/skillpoints', function (ServerRequestInterface $req, array $p, array $auth): array {
            return $this->accounts->getSkillpoints($auth['account_id']);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/account/knowledge-library', function (ServerRequestInterface $req, array $p, array $auth): array {
            return $this->accounts->getKnowledgeLibrary($auth['account_id']);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/account/characters', function (ServerRequestInterface $req, array $p, array $auth): array {
            return ['characters' => $this->accounts->listCharacters($auth['account_id'])];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/account/soul-echoes', function (ServerRequestInterface $req, array $p, array $auth): array {
            return ['soul_echoes' => $this->nation?->listSoulEchoes($auth['account_id']) ?? []];
        }, requiresAuth: true);

        // Characters
        $r->add('GET', '/api/v1/characters', function (ServerRequestInterface $req, array $p, array $auth): array {
            return ['characters' => $this->accounts->listCharacters($auth['account_id'])];
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/characters', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $char = $this->accounts->createCharacter($auth['account_id'], $b);

            if ($this->topicClient !== null) {
                $acc = $this->accounts->getAccount($auth['account_id']);
                $zoneSlug = 'ironhaven';
                if (!empty($char['zone_id'])) {
                    try {
                        $zoneSlug = (string) $this->world->getZone((string) $char['zone_id'])['slug'];
                    } catch (\Throwable) {
                        $zoneSlug = (string) $char['zone_id'];
                    }
                }
                try {
                    $this->topicClient->characterSpawn([
                        'character_id' => $char['id'],
                        'account_id' => $auth['account_id'],
                        'name' => $char['name'],
                        'species' => $char['species'],
                        'base_stats' => $char['base_stats'],
                        'preloaded_knowledge' => is_array($b['preloaded_knowledge'] ?? null) ? $b['preloaded_knowledge'] : [],
                        'starting_zone' => $zoneSlug,
                        'discord_id' => $acc['discord_id'],
                        'byond_ckey' => $acc['byond_ckey'],
                    ], $char['id']);
                } catch (\Throwable $e) {
                    $this->logger->info('Optional BYOND spawn sync deferred: ' . $e->getMessage());
                }
            }

            $char['_status'] = 201;

            return $char;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/characters/{id}', function (ServerRequestInterface $req, array $p): array {
            return $this->accounts->getCharacter($p['id']);
        }, requiresAuth: true);

        $r->add('DELETE', '/api/v1/characters/{id}', function (ServerRequestInterface $req, array $p, array $auth): array {
            $res = $this->accounts->retireOrKillCharacter($p['id'], 'retired', $auth['account_id']);
            if ($this->topicClient !== null) {
                try {
                    $this->topicClient->characterRetire($p['id'], 'voluntary', $p['id']);
                } catch (\Throwable $e) {
                    $this->logger->info('Optional BYOND retire sync deferred: ' . $e->getMessage());
                }
            }

            return $res;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/characters/{id}/stats', function (ServerRequestInterface $req, array $p): array {
            return $this->accounts->getCharacterStats($p['id']);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/characters/{id}/expertise', function (ServerRequestInterface $req, array $p): array {
            return [
                'character_id' => $p['id'],
                'expertise' => $this->accounts->getCharacterExpertise($p['id']),
            ];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/characters/{id}/knowledge', function (ServerRequestInterface $req, array $p): array {
            return [
                'character_id' => $p['id'],
                'knowledge' => $this->accounts->getCharacterKnowledge($p['id']),
            ];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/characters/{id}/inventory', function (ServerRequestInterface $req, array $p): array {
            $q = $req->getQueryParams();
            $type = isset($q['type']) ? (string) $q['type'] : null;

            return [
                'character_id' => $p['id'],
                'items' => $this->accounts->getCharacterInventory($p['id'], $type),
            ];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/characters/{id}/contracts', function (ServerRequestInterface $req, array $p): array {
            $this->accounts->getCharacterRaw($p['id']);

            return [
                'character_id' => $p['id'],
                'contracts' => $this->contracts->listContracts(['character_id' => $p['id']]),
            ];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/characters/{id}/wallet', function (ServerRequestInterface $req, array $p): array {
            return $this->accounts->getCharacterWallet($p['id']);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/characters/{id}/research-journal', function (ServerRequestInterface $req, array $p): array {
            return [
                'character_id' => $p['id'],
                'entries' => $this->accounts->getResearchJournal($p['id']),
            ];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/characters/{id}/research-journal/{knowledge_id}', function (ServerRequestInterface $req, array $p): array {
            return [
                'character_id' => $p['id'],
                'knowledge_id' => $p['knowledge_id'],
                'entries' => $this->accounts->getResearchJournal($p['id'], $p['knowledge_id']),
            ];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/characters/{id}/research-discoveries', function (ServerRequestInterface $req, array $p): array {
            return [
                'character_id' => $p['id'],
                'discoveries' => $this->accounts->getResearchDiscoveries($p['id']),
            ];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/characters/{id}/discoveries', function (ServerRequestInterface $req, array $p): array {
            return $this->accounts->getCharacterDiscoveries($p['id']);
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/characters/{id}/consume', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $consumableId = (string) ($b['consumable_id'] ?? ($b['item_id'] ?? ''));
            if ($consumableId === '') {
                throw new HttpException(400, 'MISSING_CONSUMABLE_ID', 'consumable_id is required.');
            }
            $qty = max(1, (int) ($b['quantity'] ?? 1));

            return $this->accounts->consumeItem($auth['account_id'], $p['id'], $consumableId, $qty, $this->topicClient, $this->audit);
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/characters/{id}/transfer', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $targetRegion = (string) ($b['target_region'] ?? '');
            if ($targetRegion === '') {
                throw new HttpException(400, 'MISSING_TARGET_REGION', 'target_region is required.');
            }

            return $this->accounts->transferRegion($auth['account_id'], $p['id'], $targetRegion, $this->topicClient, $this->audit);
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/characters/{id}/standing-orders', function (ServerRequestInterface $req, array $p, array $auth): array {
            return $this->requireNation()->getStandingOrders($auth['account_id'], $p['id']);
        }, requiresAuth: true);

        $r->add('PUT', '/api/v1/characters/{id}/standing-orders', function (ServerRequestInterface $req, array $p, array $auth): array {
            return $this->requireNation()->setStandingOrders($auth['account_id'], $p['id'], $this->readJsonBody($req));
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/characters/{id}/equip', function (ServerRequestInterface $req, array $p, array $auth): array {
            return $this->requireNation()->equipItem($auth['account_id'], $p['id'], $this->readJsonBody($req));
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/characters/{id}/transmogrify', function (ServerRequestInterface $req, array $p, array $auth): array {
            $res = $this->requireNation()->startTransmogrification($auth['account_id'], $p['id'], $this->readJsonBody($req));
            $res['_status'] = 201;

            return $res;
        }, requiresAuth: true, requiresWriteScope: true);

        // Contracts
        $r->add('GET', '/api/v1/contracts', function (ServerRequestInterface $req): array {
            return ['contracts' => $this->contracts->listContracts($req->getQueryParams())];
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/contracts', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $contract = $this->contracts->createContract($auth['account_id'], $b);
            $contract['_status'] = 201;

            return $contract;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/contracts/artifice', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $contract = $this->contracts->createArtificeContract($auth['account_id'], $b, $this->audit);
            $contract['_status'] = 201;

            return $contract;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/contracts/teach', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $contract = $this->contracts->createTeachContract($auth['account_id'], $b, $this->audit);
            $contract['_status'] = 201;

            return $contract;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/contracts/reclaim', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $contract = $this->contracts->createReclaimContract($auth['account_id'], $b, $this->audit);
            $contract['_status'] = 201;

            return $contract;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/contracts/excavate', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $contract = $this->contracts->createExcavateContract($auth['account_id'], $b, $this->audit);
            $contract['_status'] = 201;

            return $contract;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/contracts/{id}', function (ServerRequestInterface $req, array $p): array {
            return $this->contracts->getContract($p['id']);
        }, requiresAuth: true);

        $r->add('PATCH', '/api/v1/contracts/{id}', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);

            return $this->contracts->pauseOrResumeContract($auth['account_id'], $p['id'], (string) ($b['action'] ?? ''));
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('DELETE', '/api/v1/contracts/{id}', function (ServerRequestInterface $req, array $p, array $auth): array {
            return $this->contracts->cancelContract($auth['account_id'], $p['id']);
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/contracts/{id}/contributions', function (ServerRequestInterface $req, array $p): array {
            return [
                'contract_id' => $p['id'],
                'contributions' => $this->contracts->getContributions($p['id']),
            ];
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/contracts/{id}/contribute', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $charId = (string) ($b['character_id'] ?? '');
            if ($charId === '') {
                throw new HttpException(400, 'MISSING_CHARACTER_ID', 'character_id is required.');
            }

            return $this->contracts->contribute($auth['account_id'], $p['id'], $charId);
        }, requiresAuth: true, requiresWriteScope: true);

        $withdrawHandler = function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readOptionalJsonBody($req);
            $q = $req->getQueryParams();
            $charId = (string) ($b['character_id'] ?? $q['character_id'] ?? '');
            if ($charId === '') {
                $chars = $this->accounts->listCharacters($auth['account_id']);
                $charId = (string) ($chars[0]['id'] ?? '');
            }
            if ($charId === '') {
                throw new HttpException(400, 'MISSING_CHARACTER_ID', 'character_id is required.');
            }

            return $this->contracts->withdraw($auth['account_id'], $p['id'], $charId);
        };
        $r->add('DELETE', '/api/v1/contracts/{id}/contribute', $withdrawHandler, requiresAuth: true, requiresWriteScope: true);
        $r->add('DELETE', '/api/v1/contracts/{id}/withdraw', $withdrawHandler, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/contracts/{id}/approve/{char_id}', function (ServerRequestInterface $req, array $p, array $auth): array {
            return $this->contracts->approveContributor($auth['account_id'], $p['id'], $p['char_id']);
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/contracts/{id}/invite/{char_id}', function (ServerRequestInterface $req, array $p, array $auth): array {
            return $this->contracts->inviteContributor($auth['account_id'], $p['id'], $p['char_id']);
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/contracts/{id}/trial', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $charId = (string) ($b['character_id'] ?? '');
            if ($charId === '') {
                $contract = $this->contracts->getContract($p['id']);
                $charId = (string) $contract['owner_id'];
            }
            $params = is_array($b['parameters'] ?? null) ? $b['parameters'] : [];

            return $this->contracts->submitResearchTrial($auth['account_id'], $p['id'], $charId, $params);
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/contracts/{id}/trials', function (ServerRequestInterface $req, array $p): array {
            return [
                'contract_id' => $p['id'],
                'trials' => $this->contracts->listContractTrials($p['id']),
            ];
        }, requiresAuth: true);

        // Knowledge & Research Paths (strictly secret-redacted per authenticated account!)
        $r->add('GET', '/api/v1/knowledge', function (ServerRequestInterface $req, array $p, array $auth): array {
            $q = $req->getQueryParams();
            $charId = isset($q['character_id']) ? (string) $q['character_id'] : null;
            $discovered = $this->nation?->getDiscoveredSecretMap($auth['account_id']) ?? [];

            return $this->knowledge->listKnowledge($charId, $discovered);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/knowledge/{id}', function (ServerRequestInterface $req, array $p, array $auth): array {
            $q = $req->getQueryParams();
            $charId = isset($q['character_id']) ? (string) $q['character_id'] : null;
            $discovered = $this->nation?->getDiscoveredSecretMap($auth['account_id']) ?? [];

            return $this->knowledge->getKnowledge($p['id'], $charId, $discovered);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/knowledge/{id}/research-paths', function (ServerRequestInterface $req, array $p): array {
            $q = $req->getQueryParams();
            $charId = isset($q['character_id']) ? (string) $q['character_id'] : null;

            return $this->knowledge->getResearchPaths($p['id'], $charId);
        }, requiresAuth: true);

        // World State
        $r->add('GET', '/api/v1/world/time', function (): array {
            return [
                'epoch_ms' => (int) round(microtime(true) * 1000),
                'time_scale' => 1.0,
            ];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/zones', function (): array {
            return ['zones' => $this->world->listZones()];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/zones/{id}', function (ServerRequestInterface $req, array $p): array {
            return $this->world->getZone($p['id']);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/zones/{id}/buildings', function (ServerRequestInterface $req, array $p): array {
            return ['buildings' => $this->world->getZoneBuildings($p['id'])];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/zones/{id}/stockpile', function (ServerRequestInterface $req, array $p): array {
            return ['stockpile' => $this->world->getZoneStockpile($p['id'])];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/zones/{id}/mana', function (ServerRequestInterface $req, array $p): array {
            return $this->world->getZoneMana($p['id']);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/zones/{id}/chalice', function (ServerRequestInterface $req, array $p): array {
            return $this->world->getZoneChalice($p['id']);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/zones/{id}/treasury', function (ServerRequestInterface $req, array $p): array {
            return $this->world->getZoneTreasury($p['id']);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/zones/{id}/armory', function (ServerRequestInterface $req, array $p): array {
            return $this->requireNation()->getZoneArmory($p['id']);
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/world/zones/{id}/armory', function (ServerRequestInterface $req, array $p, array $auth): array {
            $res = $this->requireNation()->donateToArmory($auth['account_id'], $p['id'], $this->readJsonBody($req));
            $res['_status'] = 201;

            return $res;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/world/zones/{id}/ruins', function (ServerRequestInterface $req, array $p): array {
            return $this->requireNation()->listZoneRuins($p['id']);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/zones/{id}/anomalies', function (ServerRequestInterface $req, array $p): array {
            $q = $req->getQueryParams();
            $charId = isset($q['character_id']) ? (string) $q['character_id'] : null;

            return $this->requireNation()->listZoneAnomalies($p['id'], $charId);
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/events', function (ServerRequestInterface $req): array {
            $q = $req->getQueryParams();
            $limit = isset($q['limit']) ? (int) $q['limit'] : 50;

            return ['events' => $this->world->getWorldEvents($limit)];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/raids', function (ServerRequestInterface $req): array {
            $q = $req->getQueryParams();
            $zoneId = isset($q['zone_id']) ? (string) $q['zone_id'] : null;

            return ['raids' => $this->world->listRaids($zoneId)];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/raids/next', function (ServerRequestInterface $req): array {
            $q = $req->getQueryParams();
            $zoneId = isset($q['zone_id']) ? (string) $q['zone_id'] : null;

            return ['raid' => $this->world->getNextRaid($zoneId)];
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/world/raids/trigger', function (ServerRequestInterface $req): array {
            $providedSecret = $req->getHeaderLine('X-Gateway-Secret');
            $secretValid = $this->gatewaySecret !== '' && Security::tokensEqual($providedSecret, $this->gatewaySecret);
            $actorAccountId = null;
            $actorCharacterId = null;
            $b = $this->readOptionalJsonBody($req);
            $zoneRef = (string) ($b['zone_id'] ?? 'ironhaven');

            if (!$secretValid) {
                $auth = $this->authenticate($req);
                if ($auth === null) {
                    throw new HttpException(401, 'UNAUTHORIZED', 'Admin X-Gateway-Secret or authenticated zone office holder is required.');
                }
                if (!in_array('write', $auth['scopes'], true)) {
                    throw new HttpException(403, 'INSUFFICIENT_SCOPE', 'Write scope is required.');
                }
                $zone = $this->world->getZone($zoneRef);
                $charId = (string) ($b['character_id'] ?? '');
                $offices = $this->governance->listOffices($zone['id']);
                $isHolder = false;
                foreach ($offices as $off) {
                    if ($charId !== '' && ($off['holder_id'] ?? null) === $charId) {
                        $this->accounts->assertCharacterOwnedBy($charId, $auth['account_id']);
                        $isHolder = true;
                        break;
                    }
                }
                if (!$isHolder) {
                    throw new HttpException(403, 'FORBIDDEN', 'Only gateway admin secret or an active zone office holder may trigger raids.');
                }
                $actorAccountId = $auth['account_id'];
                $actorCharacterId = $charId;
            }

            $threat = isset($b['threat_override']) ? (float) $b['threat_override'] : (isset($b['intensity']) ? (float) $b['intensity'] : null);
            $archetype = isset($b['archetype']) ? (string) $b['archetype'] : null;
            $resolveNow = !empty($b['resolve_immediately']);

            $raid = $this->world->triggerRaid(
                $zoneRef,
                $threat,
                $archetype,
                $resolveNow,
                $this->topicClient,
                $this->wsHub,
                $this->audit,
                $actorAccountId,
                $actorCharacterId,
            );
            $raid['_status'] = 201;

            return $raid;
        }, requiresAuth: false);

        $r->add('GET', '/api/v1/world/regions', function (): array {
            return ['regions' => $this->world->listRegions()];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/heirlooms', function (): array {
            return ['heirlooms' => $this->requireNation()->listHeirlooms()];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/great-works', function (): array {
            return ['great_works' => $this->requireNation()->listGreatWorks()];
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/world/great-works/{id}/fund', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);

            return $this->requireNation()->fundGreatWork(
                $auth['account_id'],
                $p['id'],
                (string) ($b['character_id'] ?? ''),
                (string) ($b['zone_id'] ?? 'ironhaven'),
                (float) ($b['amount_wu'] ?? 0),
            );
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/world/great-works/{id}/contribute', function (ServerRequestInterface $req, array $p, array $auth): array {
            return $this->requireNation()->contributeGreatWork($auth['account_id'], $p['id'], $this->readJsonBody($req));
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/world/frontier-rings', function (): array {
            return ['rings' => $this->requireNation()->listFrontierRings()];
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/world/frontier-rings', function (ServerRequestInterface $req): array {
            $b = $this->readOptionalJsonBody($req);
            $ringNum = isset($b['ring_number']) && is_numeric($b['ring_number']) ? (int) $b['ring_number'] : null;
            $charId = isset($b['character_id']) ? (string) $b['character_id'] : null;
            $res = $this->requireNation()->generateFrontierRing($ringNum, $charId);
            $res['_status'] = !empty($res['created']) ? 201 : 200;

            return $res;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/world/chronicle', function (ServerRequestInterface $req): array {
            return ['entries' => $this->requireNation()->listChronicle($req->getQueryParams())];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/world/chronicle.md', function (ServerRequestInterface $req): ResponseInterface {
            $md = $this->requireNation()->renderChronicleMarkdown($req->getQueryParams());

            return new Response(
                200,
                [
                    'Content-Type' => 'text/markdown; charset=utf-8',
                    'Cache-Control' => 'no-store',
                    'Content-Length' => (string) strlen($md),
                ],
                $md
            );
        }, requiresAuth: true);

        // Audit Trail
        $r->add('GET', '/api/v1/audit/events', function (ServerRequestInterface $req, array $p, array $auth): array {
            if ($this->audit === null) {
                return ['events' => []];
            }

            return ['events' => $this->audit->listEvents($auth['account_id'], $req->getQueryParams())];
        }, requiresAuth: true);

        // Live Server-Sent Events stream (browser / Activity proxy fallback for WebSocket)
        $r->add('GET', '/api/v1/events/stream', function (ServerRequestInterface $req): ResponseInterface {
            $q = $req->getQueryParams();
            $topics = [];
            if (isset($q['topics']) && is_string($q['topics'])) {
                foreach (explode(',', $q['topics']) as $t) {
                    $trimmed = trim($t);
                    if ($trimmed !== '' && WebSocketHub::isValidTopic($trimmed)) {
                        $topics[] = $trimmed;
                    }
                }
            }
            if ($topics === []) {
                $topics = ['world'];
            }

            // One-shot mode (`?once=1`) for deterministic offline tests or HTTP polling clients
            if (($q['once'] ?? '') === '1') {
                $chunks = [WebSocketHub::formatSseEvent([
                    'topic' => 'world',
                    'event' => 'stream.connected',
                    'payload' => ['topics' => $topics],
                    'timestamp' => gmdate('c'),
                ])];
                foreach ($this->wsHub->recentEvents() as $ev) {
                    if (in_array($ev['topic'], $topics, true)) {
                        $chunks[] = WebSocketHub::formatSseEvent($ev);
                    }
                }

                return new Response(
                    200,
                    [
                        'Content-Type' => 'text/event-stream; charset=utf-8',
                        'Cache-Control' => 'no-cache, no-store',
                        'X-Accel-Buffering' => 'no',
                    ],
                    implode('', $chunks)
                );
            }

            $stream = new ThroughStream();
            $subId = 'sse:' . Uuid::v4();

            $this->wsHub->register($subId, static function (array $envelope) use ($stream): void {
                if ($stream->isWritable()) {
                    $stream->write(WebSocketHub::formatSseEvent($envelope));
                }
            }, $topics);

            $timer = Loop::addPeriodicTimer(15.0, static function () use ($stream): void {
                if ($stream->isWritable()) {
                    $stream->write(": keepalive\n\n");
                }
            });

            $cleanup = function () use ($subId, $timer): void {
                $this->wsHub->disconnect($subId);
                Loop::cancelTimer($timer);
            };
            $stream->on('close', $cleanup);
            $stream->on('error', $cleanup);

            Loop::futureTick(static function () use ($stream, $topics): void {
                if ($stream->isWritable()) {
                    $stream->write(WebSocketHub::formatSseEvent([
                        'topic' => 'world',
                        'event' => 'stream.connected',
                        'payload' => ['topics' => $topics],
                        'timestamp' => gmdate('c'),
                    ]));
                }
            });

            return new Response(
                200,
                [
                    'Content-Type' => 'text/event-stream; charset=utf-8',
                    'Cache-Control' => 'no-cache, no-store',
                    'Connection' => 'keep-alive',
                    'X-Accel-Buffering' => 'no',
                ],
                $stream
            );
        }, requiresAuth: true);

        // Market & Economy
        $r->add('GET', '/api/v1/market/listings', function (ServerRequestInterface $req): array {
            $q = $req->getQueryParams();
            $status = isset($q['status']) ? (string) $q['status'] : 'active';
            $itemType = isset($q['item_type']) ? (string) $q['item_type'] : null;

            return ['listings' => $this->economy->listMarketListings($status, $itemType)];
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/market/listings', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $listing = $this->economy->createMarketListing(
                $auth['account_id'],
                (string) ($b['character_id'] ?? ''),
                (string) ($b['item_id'] ?? ''),
                (float) ($b['price_wu'] ?? 0),
                (int) ($b['quantity'] ?? 1),
            );
            $listing['_status'] = 201;

            return $listing;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/market/buy', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);

            return $this->economy->buyMarketListing(
                $auth['account_id'],
                (string) ($b['character_id'] ?? ''),
                (string) ($b['listing_id'] ?? ''),
            );
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/market/history', function (ServerRequestInterface $req): array {
            $q = $req->getQueryParams();
            $limit = isset($q['limit']) ? (int) $q['limit'] : 50;

            return ['history' => $this->economy->getMarketHistory($limit)];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/market/commissions', function (ServerRequestInterface $req): array {
            $q = $req->getQueryParams();
            $status = isset($q['status']) ? (string) $q['status'] : 'open';
            $itemType = isset($q['item_type']) ? (string) $q['item_type'] : null;

            return ['commissions' => $this->economy->listCommissions($status, $itemType)];
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/market/commissions', function (ServerRequestInterface $req, array $p, array $auth): array {
            $res = $this->economy->createCommission($auth['account_id'], $this->readJsonBody($req));
            $res['_status'] = 201;

            return $res;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/market/commissions/{id}/fulfill', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);

            return $this->economy->fulfillCommission(
                $auth['account_id'],
                $p['id'],
                (string) ($b['character_id'] ?? ''),
                (string) ($b['item_id'] ?? ''),
            );
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/transfers', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $res = $this->economy->transferWu(
                $auth['account_id'],
                (string) ($b['from_character_id'] ?? ''),
                (string) ($b['to_character_id'] ?? ''),
                (float) ($b['amount_wu'] ?? ($b['amount'] ?? 0)),
                (string) ($b['reason'] ?? 'direct_transfer'),
            );
            $res['_status'] = 201;

            return $res;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/economy/stats', function (): array {
            return $this->economy->getEconomyStats();
        }, requiresAuth: true);

        // Governance
        $r->add('GET', '/api/v1/governance/offices', function (ServerRequestInterface $req): array {
            $q = $req->getQueryParams();

            return ['offices' => $this->governance->listOffices(isset($q['zone_id']) ? (string) $q['zone_id'] : null)];
        }, requiresAuth: true);

        $r->add('GET', '/api/v1/governance/elections', function (ServerRequestInterface $req): array {
            $q = $req->getQueryParams();

            return ['elections' => $this->governance->listElections(isset($q['zone_id']) ? (string) $q['zone_id'] : null)];
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/governance/elections/{id}/vote', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);

            return $this->governance->castVote(
                $auth['account_id'],
                $p['id'],
                (string) ($b['character_id'] ?? ''),
                (string) ($b['candidate_id'] ?? ($b['candidate_character_id'] ?? '')),
            );
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/governance/elections/{id}/nominate', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);

            return $this->governance->nominateCandidate($auth['account_id'], $p['id'], (string) ($b['character_id'] ?? ''));
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/governance/elections/{id}/close', function (ServerRequestInterface $req, array $p): array {
            $providedSecret = $req->getHeaderLine('X-Gateway-Secret');
            $secretValid = $this->gatewaySecret !== '' && Security::tokensEqual($providedSecret, $this->gatewaySecret);
            if (!$secretValid) {
                $auth = $this->authenticate($req);
                if ($auth === null) {
                    throw new HttpException(401, 'UNAUTHORIZED', 'Admin X-Gateway-Secret or authenticated zone office holder is required.');
                }
                if (!in_array('write', $auth['scopes'], true)) {
                    throw new HttpException(403, 'INSUFFICIENT_SCOPE', 'Write scope is required.');
                }
                $b = $this->readOptionalJsonBody($req);
                $charId = (string) ($b['character_id'] ?? '');
                $isHolder = false;
                foreach ($this->governance->listOffices() as $off) {
                    if ($charId !== '' && ($off['holder_id'] ?? null) === $charId) {
                        $this->accounts->assertCharacterOwnedBy($charId, $auth['account_id']);
                        $isHolder = true;
                        break;
                    }
                }
                if (!$isHolder) {
                    throw new HttpException(403, 'FORBIDDEN', 'Only gateway admin secret or an active office holder may close elections.');
                }
            }

            return $this->governance->closeElection($p['id'], $this->nation);
        }, requiresAuth: false);

        $r->add('GET', '/api/v1/governance/bounties', function (ServerRequestInterface $req): array {
            $q = $req->getQueryParams();
            $zoneId = isset($q['zone_id']) ? (string) $q['zone_id'] : null;
            $status = isset($q['status']) ? (string) $q['status'] : 'open';

            return ['bounties' => $this->governance->listBounties($zoneId, $status)];
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/governance/bounties', function (ServerRequestInterface $req, array $p, array $auth): array {
            $res = $this->governance->createBounty($auth['account_id'], $this->readJsonBody($req));
            $res['_status'] = 201;

            return $res;
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('POST', '/api/v1/governance/bounties/{id}/claim', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);

            return $this->governance->claimBounty(
                $auth['account_id'],
                $p['id'],
                (string) ($b['character_id'] ?? ''),
                is_array($b['evidence'] ?? null) ? $b['evidence'] : [],
            );
        }, requiresAuth: true, requiresWriteScope: true);

        $r->add('GET', '/api/v1/governance/policies', function (ServerRequestInterface $req): array {
            $q = $req->getQueryParams();

            return ['policies' => $this->governance->listPolicies(isset($q['zone_id']) ? (string) $q['zone_id'] : null)];
        }, requiresAuth: true);

        $r->add('POST', '/api/v1/governance/policies', function (ServerRequestInterface $req, array $p, array $auth): array {
            $b = $this->readJsonBody($req);
            $res = $this->governance->proposePolicy(
                $auth['account_id'],
                (string) ($b['character_id'] ?? ''),
                (string) ($b['zone_id'] ?? WorldService::DEFAULT_ZONE_ID),
                (string) ($b['policy_type'] ?? ''),
                is_array($b['payload'] ?? null) ? $b['payload'] : [],
            );
            $res['_status'] = 201;

            return $res;
        }, requiresAuth: true, requiresWriteScope: true);

        // WebSocket handshake descriptor (upgrades are handled on the live socket layer; HTTP GET returns protocol metadata)
        $r->add('GET', '/api/v1/ws', function (ServerRequestInterface $req): ResponseInterface {
            $wsKey = $req->getHeaderLine('Sec-WebSocket-Key');
            if ($wsKey !== '' && strtolower($req->getHeaderLine('Upgrade')) === 'websocket') {
                return new Response(
                    101,
                    [
                        'Upgrade' => 'websocket',
                        'Connection' => 'Upgrade',
                        'Sec-WebSocket-Accept' => WebSocketHub::computeAcceptKey($wsKey),
                    ]
                );
            }

            return $this->json(200, [
                'protocol' => 'websocket',
                'topics' => ['character:{id}', 'zone:{id}', 'world'],
                'recent_events' => count($this->wsHub->recentEvents()),
            ]);
        }, requiresAuth: true);
    }

    /**
     * Authenticate via Bearer JWT, X-API-Key, or `?token=<jwt>` (for WebSocket / EventSource clients) fail-closed.
     *
     * @return array{account_id: string, scopes: list<string>, auth_type: string, discord_id: ?string, byond_ckey: ?string}|null
     */
    private function authenticate(ServerRequestInterface $request): ?array
    {
        $headers = [
            'authorization' => $request->getHeaderLine('Authorization'),
            'x-api-key' => $request->getHeaderLine('X-API-Key'),
        ];

        return $this->authenticateHeadersAndQuery($headers, $request->getQueryParams());
    }

    /**
     * Reusable authenticator for both PSR-7 HTTP requests and raw RFC 6455 WebSocket upgrades.
     *
     * @param array<string, string> $headers Lowercase header map
     * @param array<string, mixed> $query Parsed query params
     * @return array{account_id: string, scopes: list<string>, auth_type: string, discord_id: ?string, byond_ckey: ?string}|null
     */
    public function authenticateHeadersAndQuery(array $headers, array $query = []): ?array
    {
        $authHeader = (string) ($headers['authorization'] ?? '');
        if ($authHeader !== '' && preg_match('/\ABearer\s+(\S+)\z/i', trim($authHeader), $m) === 1) {
            return $this->verifyJwtAuth($m[1]);
        }

        $apiKey = (string) ($headers['x-api-key'] ?? '');
        if ($apiKey !== '') {
            return $this->accounts->authenticateApiKey($apiKey);
        }

        $queryToken = isset($query['token']) && is_string($query['token']) ? trim($query['token']) : '';
        if ($queryToken !== '') {
            if (str_starts_with($queryToken, 'ia_live_')) {
                return $this->accounts->authenticateApiKey($queryToken);
            }

            return $this->verifyJwtAuth($queryToken);
        }

        return null;
    }

    /**
     * @return array{account_id: string, scopes: list<string>, auth_type: string, discord_id: ?string, byond_ckey: ?string}|null
     */
    private function verifyJwtAuth(string $jwt): ?array
    {
        $claims = $this->tokens->verifyToken($jwt);
        if ($claims !== null && !empty($claims['account_id'])) {
            return [
                'account_id' => (string) $claims['account_id'],
                'scopes' => is_array($claims['scopes'] ?? null) ? array_map('strval', $claims['scopes']) : ['read', 'write'],
                'auth_type' => 'jwt',
                'discord_id' => isset($claims['discord_id']) ? (string) $claims['discord_id'] : null,
                'byond_ckey' => isset($claims['byond_ckey']) ? (string) $claims['byond_ckey'] : null,
            ];
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonBody(ServerRequestInterface $request): array
    {
        $raw = trim((string) $request->getBody());
        if ($raw === '') {
            throw new HttpException(400, 'EMPTY_BODY', 'JSON request body is required.');
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new HttpException(400, 'INVALID_JSON', 'Request body must be valid JSON.');
        }
        if (!is_array($decoded)) {
            throw new HttpException(400, 'INVALID_JSON', 'Request body must be a JSON object.');
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function readOptionalJsonBody(ServerRequestInterface $request): array
    {
        $raw = trim((string) $request->getBody());
        if ($raw === '') {
            return [];
        }
        try {
            $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw new HttpException(400, 'INVALID_JSON', 'Request body must be valid JSON.');
        }

        return is_array($decoded) ? $decoded : [];
    }

    private function requireNation(): DiscoveryAndNationService
    {
        if ($this->nation === null) {
            throw new HttpException(503, 'NATION_SERVICE_UNAVAILABLE', 'Discovery & Nation service is not configured.');
        }

        return $this->nation;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $extraHeaders
     */
    private function json(int $status, array $payload, array $extraHeaders = []): Response
    {
        $payload['server_time'] = gmdate('c');
        $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return new Response(
            $status,
            array_merge(
                [
                    'Content-Type' => 'application/json; charset=utf-8',
                    'Cache-Control' => 'no-store',
                    'Content-Length' => (string) strlen($encoded),
                ],
                $extraHeaders
            ),
            $encoded
        );
    }
}
