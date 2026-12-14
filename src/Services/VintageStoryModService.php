<?php

namespace TheStruggler\VintageStoryModManager\Services;

use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use Exception;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use ZipArchive;

class VintageStoryModService
{
    protected const DOWNLOAD_TIMEOUT = 120;
    protected const CATALOG_CACHE_MINUTES = 15;
    protected const MOD_DETAIL_CACHE_MINUTES = 15;
    protected const GAME_VERSIONS_CACHE_MINUTES = 60;

    public function getModsFolder(Server $server): string
    {
        if ($this->folderExists($server, '/data/Mods')) {
            return '/data/Mods';
        }

        if ($this->folderExists($server, '/Mods')) {
            return '/Mods';
        }

        return '/data/Mods';
    }

    public function getModConfigFolder(Server $server): string
    {
        if ($this->folderExists($server, '/data/ModConfig')) {
            return '/data/ModConfig';
        }

        if ($this->folderExists($server, '/ModConfig')) {
            return '/ModConfig';
        }

        return '/data/ModConfig';
    }

    public function folderExists(Server $server, string $folder): bool
    {
        try {
            app(DaemonFileRepository::class)->setServer($server)->getDirectory($folder);
            return true;
        } catch (Exception) {
            return false;
        }
    }

    public function clearApiCaches(?Server $server = null): void
    {
        Cache::forget('vs_moddb:catalog:all');
        Cache::forget('vs_moddb:gameversions');
        if ($server) {
            Cache::forget("vs_server_version:{$server->id}");
        }
    }

    public function getServerGameVersion(Server $server): ?string
    {
        $vars = $server->variables()->get();

        foreach (['VERSION', 'VS_VERSION', 'VINTAGESTORY_VERSION', 'GAME_VERSION'] as $envName) {
            $match = $vars->first(fn ($v) => strtoupper((string) $v->env_variable) === $envName);
            $val = trim((string) ($match?->server_value ?? ''));
            if ($val !== '' && !in_array(strtolower($val), ['latest', 'stable', 'unstable', 'prerelease'], true)) {
                return ltrim($val, 'vV');
            }
        }

        return Cache::remember("vs_server_version:{$server->id}", now()->addMinutes(10), function () use ($server) {
            $repo = app(DaemonFileRepository::class)->setServer($server);

            foreach (['/server/assets/version.txt', '/assets/version.txt', '/vintagestory/assets/version.txt'] as $verPath) {
                try {
                    $raw = trim((string) $repo->getContent($verPath));
                    if ($raw !== '' && preg_match('/v?(\d+\.\d+\.\d+(?:-[a-z0-9.]+)?)/i', $raw, $m)) {
                        return $m[1];
                    }
                } catch (Exception) {
                }
            }

            foreach (['/data/Logs/server-main.log', '/Logs/server-main.log'] as $logPath) {
                try {
                    $log = (string) $repo->getContent($logPath);
                    if (preg_match('/(?:Server|Game)\s+version[:\s]+v?(\d+\.\d+\.\d+(?:-[a-z0-9.]+)?)/i', substr($log, 0, 4096), $m)) {
                        return $m[1];
                    }
                } catch (Exception) {
                }
            }

            return null;
        });
    }

    /**
     * Filter out retracted or non-downloadable releases from Mod DB API responses.
     *
     * @param  array<int, array<string, mixed>>  $releases
     * @return array<int, array<string, mixed>>
     */
    public function filterValidReleases(array $releases): array
    {
        return array_values(array_filter($releases, function (array $rel) {
            if (!empty($rel['retracted']) || !empty($rel['retractionReason'])) {
                return false;
            }
            return !empty($rel['mainfile']);
        }));
    }

    /**
     * Download a mod archive from Wings into memory and parse its internal modinfo.json.
     *
     * @return array<string, mixed>|null
     */
    public function readArchiveModInfo(Server $server, string $folder, string $filename, int $size = 0, ?string $modifiedAt = null): ?array
    {
        if (!class_exists(ZipArchive::class) || $size > 5242880) {
            return null;
        }

        $cacheKey = 'vs_modinfo_v2:' . md5("{$server->id}|{$folder}|{$filename}|{$size}|{$modifiedAt}");

        return Cache::remember($cacheKey, now()->addHours(12), function () use ($server, $folder, $filename) {
            $stream = fopen('php://temp', 'r+b');
            if ($stream === false) {
                return null;
            }

            try {
                $fullPath = rtrim($folder, '/') . '/' . ltrim($filename, '/');
                $response = app(DaemonFileRepository::class)
                    ->setServer($server)
                    ->getHttpClient()
                    ->timeout(30)
                    ->get("/api/servers/{$server->uuid}/files/contents", [
                        'query' => ['file' => $fullPath],
                    ]);

                if (!$response->successful()) {
                    return null;
                }

                fwrite($stream, $response->body()); rewind($stream); $uri = stream_get_meta_data($stream)['uri'] ?? '';

                $zip = new ZipArchive();
                if ($zip->open($uri) !== true) {
                    return null;
                }

                $rawJson = null;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entryName = $zip->getNameIndex($i);
                    if ($entryName !== false && preg_match('#(?:^|/)modinfo\.json$#i', $entryName)) {
                        $rawJson = $zip->getFromIndex($i);
                        break;
                    }
                }
                $zip->close();

                if (!is_string($rawJson) || $rawJson === '') {
                    return null;
                }

                $rawJson = preg_replace('/^\xEF\xBB\xBF/', '', $rawJson);
                // Strip // line comments, /* */ block comments, and trailing commas common in VS modinfo.json files
                $cleanJson = preg_replace('~//[^\r\n]*|/\*.*?\*/~s', '', $rawJson);
                $cleanJson = preg_replace('/,\s*([\}\]])/', '$1', $cleanJson);
                $decoded = json_decode($cleanJson, true);

                if (!is_array($decoded)) {
                    return null;
                }

                $normalized = [];
                foreach ($decoded as $k => $v) {
                    $normalized[strtolower((string) $k)] = $v;
                }

                $rawDeps = is_array($normalized['dependencies'] ?? null) ? $normalized['dependencies'] : [];
                $deps = [];
                foreach ($rawDeps as $depKey => $depVer) {
                    $cleanKey = strtolower(trim((string) $depKey));
                    if ($cleanKey !== '') {
                        $deps[$cleanKey] = trim((string) $depVer);
                    }
                }

                return [
                    'modid' => strtolower(trim((string) ($normalized['modid'] ?? ''))),
                    'name' => trim((string) ($normalized['name'] ?? '')),
                    'version' => ltrim(trim((string) ($normalized['version'] ?? '')), 'vV'),
                    'authors' => is_array($normalized['authors'] ?? null) ? $normalized['authors'] : [],
                    'side' => strtolower(trim((string) ($normalized['side'] ?? 'both'))),
                    'dependencies' => $deps,
                ];
            } catch (Exception) {
                return null;
            } finally {
                fclose($stream);
            }
        });
    }

    /**
     * Map installed mod IDs/names to matching JSON config files in /data/ModConfig.
     *
     * @return array<string, string> [lowercase_stem => filename.json]
     */
    public function getModConfigFilesMap(Server $server): array
    {
        $configFolder = $this->getModConfigFolder($server);
        $files = $this->listFolder($server, $configFolder);
        $map = [];

        foreach ($files as $file) {
            if (!is_array($file) || empty($file['name'])) {
                continue;
            }
            $name = (string) $file['name'];
            if (str_ends_with(strtolower($name), '.json')) {
                $stem = strtolower(preg_replace('/\.json$/i', '', $name));
                $cleanStem = preg_replace('/[^a-z0-9]/', '', $stem);
                $map[$stem] = $name;
                if ($cleanStem !== '') {
                    $map[$cleanStem] = $name;
                }
            }
        }

        return $map;
    }

    public function readModConfigContent(Server $server, string $configFilename): string
    {
        if (basename($configFilename) !== $configFilename || !str_ends_with(strtolower($configFilename), '.json')) {
            throw new Exception('Invalid config filename.');
        }

        $folder = $this->getModConfigFolder($server);
        return (string) app(DaemonFileRepository::class)
            ->setServer($server)
            ->getContent(join_paths($folder, $configFilename));
    }

    public function saveModConfigContent(Server $server, string $configFilename, string $jsonContent): void
    {
        if (basename($configFilename) !== $configFilename || !str_ends_with(strtolower($configFilename), '.json')) {
            throw new Exception('Invalid config filename.');
        }

        json_decode($jsonContent, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new Exception('Invalid JSON: ' . json_last_error_msg());
        }

        $folder = $this->getModConfigFolder($server);
        app(DaemonFileRepository::class)
            ->setServer($server)
            ->putContent(join_paths($folder, $configFilename), $jsonContent);
    }

    /**
     * @param  array<int, array<string, mixed>>|null  $preloadedMods
     * @return array{
     *   missing: array<string, array{dep_modid: string, required_version: string, status: string, required_by: array<int, string>, catalog_mod: array<string, mixed>|null}>,
     *   broken_parents: array<string, array<int, string>>
     * }
     */
    public function getDependencyIssues(Server $server, ?array $preloadedMods = null, bool $includeLogFailsafe = true): array
    {
        $mods = $preloadedMods ?? $this->getInstalledModFiles($server, false);

        $enabledByModId = [];
        foreach ($mods as $mod) {
            if (!($mod['enabled'] ?? true)) {
                continue;
            }
            $id = strtolower(trim((string) ($mod['modidstr'] ?? '')));
            if ($id !== '') {
                $enabledByModId[$id] = $mod;
            }
        }

        $missing = [];
        $brokenParents = [];

        foreach ($mods as $mod) {
            if (!($mod['enabled'] ?? true)) {
                continue;
            }

            $parentId = strtolower(trim((string) ($mod['modidstr'] ?? $mod['name'] ?? '')));
            $deps = is_array($mod['dependencies'] ?? null) ? $mod['dependencies'] : [];

            foreach ($deps as $depModId => $reqVersion) {
                $depModId = strtolower(trim((string) $depModId));
                if ($depModId === '' || in_array($depModId, ['game', 'creative', 'survival'], true)) {
                    continue;
                }

                $cleanReq = ltrim(trim((string) $reqVersion), 'vV*');
                $installedDep = $enabledByModId[$depModId] ?? null;
                $issueStatus = null;

                if (!$installedDep) {
                    $issueStatus = 'Missing';
                } elseif ($cleanReq !== '' && $cleanReq !== '0.0.0') {
                    $installedVer = ltrim(trim((string) ($installedDep['version'] ?? '')), 'vV');
                    if ($installedVer !== '' && $installedVer !== '—' && version_compare($installedVer, $cleanReq, '<')) {
                        $issueStatus = "Version mismatch (has {$installedVer})";
                    }
                }

                if ($issueStatus !== null) {
                    $brokenParents[$parentId][] = "{$depModId}@" . ($cleanReq ?: '*') . " ({$issueStatus})";

                    if (!isset($missing[$depModId])) {
                        $missing[$depModId] = [
                            'dep_modid' => $depModId,
                            'required_version' => $cleanReq ?: '0.0.0',
                            'status' => $issueStatus,
                            'required_by' => [],
                            'catalog_mod' => null,
                        ];
                    } elseif ($cleanReq !== '' && version_compare($cleanReq, ltrim($missing[$depModId]['required_version'], 'vV'), '>')) {
                        $missing[$depModId]['required_version'] = $cleanReq;
                    }

                    if (!in_array($parentId, $missing[$depModId]['required_by'], true)) {
                        $missing[$depModId]['required_by'][] = $parentId;
                    }
                }
            }
        }

        if ($includeLogFailsafe) {
            $logIssues = $this->getLogDependencyIssues($server);
            foreach ($logIssues['missing'] as $depModId => $logEntry) {
                if (!isset($missing[$depModId])) {
                    $missing[$depModId] = $logEntry;
                } else {
                    foreach ($logEntry['required_by'] as $parent) {
                        if (!in_array($parent, $missing[$depModId]['required_by'], true)) {
                            $missing[$depModId]['required_by'][] = $parent;
                        }
                    }
                }
            }
            foreach ($logIssues['broken_parents'] as $parentId => $errs) {
                foreach ($errs as $err) {
                    if (!in_array($err, $brokenParents[$parentId] ?? [], true)) {
                        $brokenParents[$parentId][] = $err;
                    }
                }
            }
        }

        if (!empty($missing)) {
            $catalogByModIdStr = [];
            foreach ($this->getCatalog() as $catMod) {
                foreach (($catMod['modidstrs'] ?? []) as $idStr) {
                    if (is_string($idStr) && $idStr !== '') {
                        $catalogByModIdStr[strtolower($idStr)] = $catMod;
                    }
                }
                if (!empty($catMod['modidstr'])) {
                    $catalogByModIdStr[strtolower((string) $catMod['modidstr'])] = $catMod;
                }
            }

            foreach ($missing as $depId => &$entry) {
                $entry['catalog_mod'] = $catalogByModIdStr[$depId] ?? null;
            }
            unset($entry);
        }

        return [
            'missing' => $missing,
            'broken_parents' => $brokenParents,
        ];
    }

    /**
     * @return array{
     *   missing: array<string, array{dep_modid: string, required_version: string, status: string, required_by: array<int, string>, catalog_mod: array<string, mixed>|null}>,
     *   broken_parents: array<string, array<int, string>>
     * }
     */
    public function getLogDependencyIssues(Server $server): array
    {
        $repo = app(DaemonFileRepository::class)->setServer($server);
        $logContent = null;

        foreach (['/data/Logs/server-main.log', '/Logs/server-main.log'] as $logPath) {
            try {
                $logContent = (string) $repo->getContent($logPath);
                if ($logContent !== '') {
                    break;
                }
            } catch (Exception) {
            }
        }

        if (!$logContent) {
            return ['missing' => [], 'broken_parents' => []];
        }

        $lines = preg_split('/\r\n|\r|\n/', $logContent) ?: [];

        $startIndex = 0;
        foreach ($lines as $idx => $line) {
            if (preg_match('/Found\s+\d+\s+mods\s*\(/i', $line)) {
                $startIndex = $idx;
            }
        }

        $recentLines = array_slice($lines, $startIndex, 200);
        $missing = [];
        $brokenParents = [];

        foreach ($recentLines as $line) {
            if (str_contains($line, 'has dependency errors itself')) {
                if (preg_match('/\[(?:Server\s+)?Error\]\s*\[([^\]]+)\]\s*([^\s@]+)@([^\s]+)/i', $line, $cm)) {
                    $parentMod = strtolower(trim($cm[1]));
                    $brokenParents[$parentMod][] = trim($cm[2]) . '@' . trim($cm[3]) . ' (sub-dependency error)';
                }
                continue;
            }

            if (preg_match('/\[(?:Server\s+)?Error\]\s*\[([^\]]+)\]\s+([a-z0-9_.-]+)@([^\s]+)\s+-\s+(Missing|Version mismatch[^\r\n]*)/i', $line, $m)) {
                $parentMod = strtolower(trim($m[1]));
                $depModId = strtolower(trim($m[2]));
                $reqVersion = trim($m[3]);
                $reason = trim($m[4]);

                if (in_array($depModId, ['game', 'creative', 'survival'], true)) {
                    continue;
                }

                $brokenParents[$parentMod][] = "{$depModId}@{$reqVersion} ({$reason})";

                if (!isset($missing[$depModId])) {
                    $missing[$depModId] = [
                        'dep_modid' => $depModId,
                        'required_version' => $reqVersion,
                        'status' => $reason,
                        'required_by' => [],
                        'catalog_mod' => null,
                    ];
                } elseif (version_compare(ltrim($reqVersion, 'vV'), ltrim($missing[$depModId]['required_version'], 'vV'), '>')) {
                    $missing[$depModId]['required_version'] = $reqVersion;
                }

                if (!in_array($parentMod, $missing[$depModId]['required_by'], true)) {
                    $missing[$depModId]['required_by'][] = $parentMod;
                }
            }
        }

        return [
            'missing' => $missing,
            'broken_parents' => $brokenParents,
        ];
    }

    /**
     * Multi-pass transitive dependency resolver (up to 3 depth hops).
     *
     * @return array{installed: array<int, string>, failed: array<int, string>}
     */
    public function resolveMissingDependencies(Server $server): array
    {
        $installed = [];
        $failed = [];
        $attempted = [];
        $serverVer = $this->getServerGameVersion($server);

        for ($pass = 1; $pass <= 3; $pass++) {
            $issues = $this->getDependencyIssues($server, null, $pass === 1);
            $missing = $issues['missing'] ?? [];

            $pending = array_filter(
                $missing,
                fn (array $item, string $depId) => !isset($attempted[$depId]),
                ARRAY_FILTER_USE_BOTH
            );

            if (empty($pending)) {
                break;
            }

            $installedMods = $this->getInstalledModFiles($server, false);
            $installedByStr = [];
            foreach ($installedMods as $im) {
                if (!empty($im['modidstr'])) {
                    $installedByStr[strtolower((string) $im['modidstr'])] = $im;
                }
            }

            foreach ($pending as $depId => $info) {
                $attempted[$depId] = true;
                $catMod = $info['catalog_mod'] ?? null;
                $lookupKey = $catMod['modid'] ?? $depId;
                $details = $this->getModDetails($lookupKey);

                $releases = $this->filterValidReleases($details['releases'] ?? []);
                if (!$details || empty($releases)) {
                    $failed[] = "{$depId} (not found on Mod DB)";
                    continue;
                }

                $minVer = ltrim((string) $info['required_version'], 'vV');

                $validMinReleases = array_values(array_filter($releases, function (array $rel) use ($minVer) {
                    $relVer = ltrim((string) ($rel['modversion'] ?? ''), 'vV');
                    return $relVer !== '' && ($minVer === '0.0.0' || version_compare($relVer, $minVer, '>='));
                }));

                $candidates = !empty($validMinReleases) ? $validMinReleases : $releases;
                $chosenRelease = $this->findBestCompatibleRelease($candidates, $serverVer) ?? $candidates[0];

                $existingFile = $installedByStr[$depId]['filename'] ?? null;

                $modSummary = [
                    'modid' => $details['modid'] ?? ($catMod['modid'] ?? null),
                    'modidstr' => $details['modidstr'] ?? $depId,
                    'name' => $details['name'] ?? ($catMod['name'] ?? $depId),
                    'author' => $details['author'] ?? ($catMod['author'] ?? 'Unknown'),
                ];

                try {
                    $savedAs = $this->downloadModRelease($server, $modSummary, $chosenRelease, $existingFile);
                    $installed[] = "{$modSummary['name']} v" . ($chosenRelease['modversion'] ?? '?') . " ({$savedAs})";
                } catch (Exception $e) {
                    $failed[] = "{$depId}: " . $e->getMessage();
                }
            }
        }

        return [
            'installed' => $installed,
            'failed' => $failed,
        ];
    }

    /**
     * Batch-upgrade all installed mods that have a compatible newer release.
     *
     * @return array{updated: array<int, string>, failed: array<int, string>}
     */
    public function updateAllCompatibleMods(Server $server): array
    {
        $mods = $this->getInstalledModFiles($server, true);
        $serverVer = $this->getServerGameVersion($server);

        $updated = [];
        $failed = [];

        foreach ($mods as $mod) {
            if (!($mod['has_update'] ?? false)) {
                continue;
            }

            $targetRelease = $mod['latest_release'] ?? null;
            if (!$targetRelease && !empty($mod['modid'])) {
                $details = $this->getModDetails($mod['modid']);
                $releases = $this->filterValidReleases($details['releases'] ?? []);
                $targetRelease = $this->findBestCompatibleRelease($releases, $serverVer);
            }

            if (!$targetRelease) {
                $failed[] = ($mod['name'] ?? $mod['filename']) . ': No compatible release found';
                continue;
            }

            try {
                $savedAs = $this->downloadModRelease($server, $mod, $targetRelease, $mod['filename']);
                $updated[] = ($mod['name'] ?? $savedAs) . ' → v' . ($targetRelease['modversion'] ?? '?');
            } catch (Exception $e) {
                $failed[] = ($mod['name'] ?? $mod['filename']) . ': ' . $e->getMessage();
            }
        }

        return [
            'updated' => $updated,
            'failed' => $failed,
        ];
    }

    /**
     * Build a portable JSON snapshot of the current mod list.
     */
    public function exportModpackJson(Server $server): string
    {
        $mods = $this->getInstalledModFiles($server, false);
        $items = array_map(fn (array $m) => [
            'modid' => $m['modid'],
            'modidstr' => $m['modidstr'],
            'name' => $m['name'],
            'version' => $m['version'],
            'release_id' => $m['release_id'],
            'enabled' => $m['enabled'],
            'filename' => $m['filename'],
        ], $mods);

        return json_encode([
            'format' => 'pelican-vs-modpack-v1',
            'exported_at' => now()->toIso8601String(),
            'server_version' => $this->getServerGameVersion($server),
            'mods' => $items,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Import a modpack JSON snapshot and install any missing mods.
     *
     * @return array{installed: array<int, string>, skipped: int, failed: array<int, string>}
     */
    public function importModpackJson(Server $server, string $rawJson): array
    {
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded) || !is_array($decoded['mods'] ?? null)) {
            throw new Exception('Invalid modpack JSON format.');
        }

        $serverVer = $this->getServerGameVersion($server);
        $existing = $this->getInstalledModFiles($server, false);
        $existingIds = [];
        foreach ($existing as $ex) {
            if (!empty($ex['modidstr'])) {
                $existingIds[strtolower((string) $ex['modidstr'])] = true;
            }
        }

        $catalogByStr = [];
        foreach ($this->getCatalog() as $catMod) {
            if (!empty($catMod['modidstr'])) {
                $catalogByStr[strtolower((string) $catMod['modidstr'])] = $catMod;
            }
        }

        $installed = [];
        $failed = [];
        $skipped = 0;

        foreach ($decoded['mods'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $modIdStr = strtolower(trim((string) ($entry['modidstr'] ?? '')));
            if ($modIdStr === '' || isset($existingIds[$modIdStr])) {
                $skipped++;
                continue;
            }

            $lookupId = $entry['modid'] ?? ($catalogByStr[$modIdStr]['modid'] ?? $modIdStr);
            $details = $this->getModDetails($lookupId);
            $releases = $this->filterValidReleases($details['releases'] ?? []);

            if (!$details || empty($releases)) {
                $failed[] = "{$modIdStr} (not found on Mod DB)";
                continue;
            }

            $targetRelease = null;
            $wantedVersion = ltrim((string) ($entry['version'] ?? ''), 'vV');
            if ($wantedVersion !== '' && $wantedVersion !== '—') {
                foreach ($releases as $rel) {
                    if (ltrim((string) ($rel['modversion'] ?? ''), 'vV') === $wantedVersion) {
                        $targetRelease = $rel;
                        break;
                    }
                }
            }

            $targetRelease = $targetRelease
                ?? $this->findBestCompatibleRelease($releases, $serverVer)
                ?? $releases[0];

            $modSummary = [
                'modid' => $details['modid'] ?? null,
                'modidstr' => $details['modidstr'] ?? $modIdStr,
                'name' => $details['name'] ?? ($entry['name'] ?? $modIdStr),
                'author' => $details['author'] ?? 'Unknown',
            ];

            try {
                $savedAs = $this->downloadModRelease($server, $modSummary, $targetRelease);
                if (($entry['enabled'] ?? true) === false) {
                    $this->toggleModFile($server, $savedAs);
                }
                $installed[] = "{$modSummary['name']} v" . ($targetRelease['modversion'] ?? '?');
                $existingIds[$modIdStr] = true;
            } catch (Exception $e) {
                $failed[] = "{$modIdStr}: " . $e->getMessage();
            }
        }

        return [
            'installed' => $installed,
            'skipped' => $skipped,
            'failed' => $failed,
        ];
    }

    public function findBestCompatibleRelease(array $releases, ?string $serverVersion): ?array
    {
        $releases = $this->filterValidReleases($releases);
        if (empty($releases)) {
            return null;
        }

        if (!$serverVersion) {
            return $releases[0];
        }

        $cleanServer = ltrim($serverVersion, 'vV');
        $serverParts = explode('.', $cleanServer);
        $serverMinorBranch = count($serverParts) >= 2 ? "{$serverParts[0]}.{$serverParts[1]}" : $cleanServer;

        foreach ($releases as $rel) {
            $tags = array_map(fn ($t) => ltrim((string) $t, 'vV'), $rel['tags'] ?? []);
            if (in_array($cleanServer, $tags, true)) {
                return $rel;
            }
        }

        foreach ($releases as $rel) {
            $tags = array_map(fn ($t) => ltrim((string) $t, 'vV'), $rel['tags'] ?? []);
            foreach ($tags as $tag) {
                if (str_starts_with($tag, $serverMinorBranch . '.') || $tag === $serverMinorBranch) {
                    return $rel;
                }
            }
        }

        return null;
    }

    public function isReleaseCompatibleWithServer(array $release, ?string $serverVersion): bool
    {
        if (!$serverVersion) {
            return true;
        }

        $cleanServer = ltrim($serverVersion, 'vV');
        $serverParts = explode('.', $cleanServer);
        $serverMinorBranch = count($serverParts) >= 2 ? "{$serverParts[0]}.{$serverParts[1]}" : $cleanServer;

        $tags = array_map(fn ($t) => ltrim((string) $t, 'vV'), $release['tags'] ?? []);
        if (empty($tags)) {
            return true;
        }

        foreach ($tags as $tag) {
            if ($tag === $cleanServer || str_starts_with($tag, $serverMinorBranch . '.') || $tag === $serverMinorBranch) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, array<string, mixed>> */
    public function listFolder(Server $server, string $folder): array
    {
        try {
            $files = app(DaemonFileRepository::class)->setServer($server)->getDirectory($folder);
        } catch (RequestException $exception) {
            if ($exception->response?->status() === 404) {
                return [];
            }
            throw $exception;
        }

        if (isset($files['error'])) {
            throw new Exception("Daemon error listing $folder: " . (is_string($files['error']) ? $files['error'] : 'unknown'));
        }

        return is_array($files) ? $files : [];
    }

    public function fileExists(Server $server, string $folder, string $filename): bool
    {
        foreach ($this->listFolder($server, $folder) as $file) {
            if (is_array($file) && ($file['name'] ?? null) === $filename) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, string> [tagid => versionName] */
    public function getGameVersions(): array
    {
        return Cache::remember('vs_moddb:gameversions', now()->addMinutes(self::GAME_VERSIONS_CACHE_MINUTES), function () {
            try {
                $response = Http::asJson()
                    ->timeout(10)
                    ->connectTimeout(5)
                    ->throw()
                    ->get('https://mods.vintagestory.at/api/gameversions')
                    ->json();

                $versions = $response['gameversions'] ?? [];
                if (!is_array($versions)) {
                    return [];
                }

                $versions = array_reverse($versions);

                $options = [];
                foreach ($versions as $gv) {
                    if (!empty($gv['tagid']) && !empty($gv['name'])) {
                        $options[(string) $gv['tagid']] = (string) $gv['name'];
                    }
                }

                return $options;
            } catch (Exception $exception) {
                report($exception);
                return [];
            }
        });
    }

    /** @return array<int, array<string, mixed>> */
    public function getCatalog(?string $gameVersionTagId = null): array
    {
        $cacheKey = $gameVersionTagId ? "vs_moddb:catalog:gv:{$gameVersionTagId}" : 'vs_moddb:catalog:all';

        return Cache::remember($cacheKey, now()->addMinutes(self::CATALOG_CACHE_MINUTES), function () use ($gameVersionTagId) {
            try {
                $query = [];
                if ($gameVersionTagId) {
                    $query['gv'] = $gameVersionTagId;
                }

                $response = Http::asJson()
                    ->timeout(15)
                    ->connectTimeout(5)
                    ->throw()
                    ->get('https://mods.vintagestory.at/api/mods', $query)
                    ->json();

                return is_array($response['mods'] ?? null) ? $response['mods'] : [];
            } catch (Exception $exception) {
                report($exception);
                return [];
            }
        });
    }

    /** @return array<string, mixed>|null */
    public function getModDetails(string|int $modId): ?array
    {
        return Cache::remember("vs_moddb:mod:{$modId}", now()->addMinutes(self::MOD_DETAIL_CACHE_MINUTES), function () use ($modId) {
            try {
                $response = Http::asJson()
                    ->timeout(10)
                    ->connectTimeout(5)
                    ->throw()
                    ->get("https://mods.vintagestory.at/api/mod/{$modId}")
                    ->json();

                return is_array($response['mod'] ?? null) ? $response['mod'] : null;
            } catch (Exception $exception) {
                report($exception);
                return null;
            }
        });
    }

    /**
     * @param  array<int, string|int>  $modIds
     * @return array<string, array<string, mixed>|null>
     */
    public function getModDetailsBulk(array $modIds): array
    {
        $modIds = array_values(array_unique(array_filter(array_map(fn ($id) => (string) $id, $modIds))));
        if (empty($modIds)) {
            return [];
        }

        $results = [];
        $missing = [];

        foreach ($modIds as $id) {
            $cached = Cache::get("vs_moddb:mod:{$id}");
            if (is_array($cached)) {
                $results[$id] = $cached;
            } else {
                $missing[] = $id;
            }
        }

        if (empty($missing)) {
            return $results;
        }

        try {
            $responses = Http::pool(fn (Pool $pool) => array_map(
                fn (string $id) => $pool->as($id)
                    ->asJson()
                    ->timeout(10)
                    ->connectTimeout(5)
                    ->get("https://mods.vintagestory.at/api/mod/{$id}"),
                $missing
            ));
        } catch (Exception $exception) {
            report($exception);
            $responses = [];
        }

        foreach ($missing as $id) {
            $response = $responses[$id] ?? null;
            if ($response instanceof Response && $response->successful()) {
                $mod = $response->json()['mod'] ?? null;
                if (is_array($mod)) {
                    Cache::put("vs_moddb:mod:{$id}", $mod, now()->addMinutes(self::MOD_DETAIL_CACHE_MINUTES));
                    $results[$id] = $mod;
                    continue;
                }
            }
            $results[$id] = null;
        }

        return $results;
    }

    /** @return array<string, array<string, mixed>> */
    public function getMetadataMap(Server $server, string $folder): array
    {
        try {
            $content = app(DaemonFileRepository::class)
                ->setServer($server)
                ->getContent(join_paths($folder, '.vs-mods-metadata.json'));

            $decoded = json_decode($content, true);
            return is_array($decoded) ? $decoded : [];
        } catch (FileNotFoundException) {
            return [];
        } catch (Exception) {
            return [];
        }
    }

    public function saveMetadataEntry(Server $server, string $folder, string $filename, array $entry, ?string $oldFilename = null): void
    {
        try {
            $map = $this->getMetadataMap($server, $folder);
            if ($oldFilename && $oldFilename !== $filename) {
                unset($map[$oldFilename], $map[$oldFilename . '.disabled']);
            }
            $map[$filename] = $entry;

            app(DaemonFileRepository::class)
                ->setServer($server)
                ->putContent(
                    join_paths($folder, '.vs-mods-metadata.json'),
                    json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                );
        } catch (Exception $exception) {
            report($exception);
        }
    }

    public function removeMetadataEntry(Server $server, string $folder, string $filename): void
    {
        try {
            $map = $this->getMetadataMap($server, $folder);
            unset($map[$filename], $map[$filename . '.disabled'], $map[preg_replace('/\.disabled$/i', '', $filename)]);

            app(DaemonFileRepository::class)
                ->setServer($server)
                ->putContent(
                    join_paths($folder, '.vs-mods-metadata.json'),
                    json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
                );
        } catch (Exception $exception) {
            report($exception);
        }
    }

    /** @return array<int, array<string, mixed>> */
    public function getInstalledModFiles(Server $server, bool $checkUpdates = true): array
    {
        $folder = $this->getModsFolder($server);
        $files = $this->listFolder($server, $folder);
        $metaMap = $this->getMetadataMap($server, $folder);
        $configMap = $this->getModConfigFilesMap($server);
        $serverVersion = $this->getServerGameVersion($server);

        $catalogById = [];
        $catalogList = $this->getCatalog();
        foreach ($catalogList as $catMod) {
            if (!empty($catMod['modid'])) {
                $catalogById[(string) $catMod['modid']] = $catMod;
            }
            // /api/mods returns "modidstrs" as an array of modid strings
            foreach (($catMod['modidstrs'] ?? []) as $idStr) {
                if (is_string($idStr) && $idStr !== '') {
                    $catalogById[strtolower($idStr)] = $catMod;
                    $cleanIdStr = strtolower(preg_replace('/[^a-z0-9]/i', '', $idStr));
                    if ($cleanIdStr !== '' && !isset($catalogById[$cleanIdStr])) {
                        $catalogById[$cleanIdStr] = $catMod;
                    }
                }
            }
            if (!empty($catMod['modidstr'])) {
                $catalogById[strtolower((string) $catMod['modidstr'])] = $catMod;
            }
            if (!empty($catMod['name'])) {
                $rawCatName = (string) $catMod['name'];
                $catalogById[strtolower(preg_replace('/[^a-z0-9]/i', '', $rawCatName))] = $catMod;
                $strippedCatName = preg_replace('/\s+v?\d+\.\d+(?:\.\d+)?(?:-[a-z0-9.]+)?$/i', '', $rawCatName);
                $cleanStripped = strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $strippedCatName));
                if ($cleanStripped !== '' && !isset($catalogById[$cleanStripped])) {
                    $catalogById[$cleanStripped] = $catMod;
                }
            }
        }

        $mods = [];
        $modIdsToCheck = [];

        foreach ($files as $file) {
            if (!is_array($file) || empty($file['name'])) {
                continue;
            }

            $filename = $file['name'];
            $lower = strtolower($filename);

            if (!str_ends_with($lower, '.zip') && !str_ends_with($lower, '.zip.disabled')) {
                continue;
            }

            $enabled = !str_ends_with($lower, '.disabled');
            $baseZip = $enabled ? $filename : substr($filename, 0, -9);

            $meta = $metaMap[$filename] ?? $metaMap[$baseZip] ?? null;
            $size = (int) ($file['size'] ?? 0);
            $modifiedAt = $file['modified_at'] ?? null;

            $archiveInfo = $this->readArchiveModInfo($server, $folder, $filename, $size, $modifiedAt);

            $stem = preg_replace('/\.zip$/i', '', $baseZip);
            $parsedVersion = '—';
            $slugGuess = $stem;

            if (preg_match('/^(.+?)[-_]v(\d+\.\d+(?:\.\d+)?(?:-[a-z0-9.]+)?)$/i', $stem, $m)) {
                $slugGuess = preg_replace('/[-_]\d+\.\d+(?:\.\d+)?$/', '', $m[1]);
                $parsedVersion = $m[2];
            } elseif (preg_match('/^(.+?)v(\d+\.\d+(?:\.\d+)?(?:-[a-z0-9.]+)?)$/i', $stem, $m)) {
                $slugGuess = $m[1];
                $parsedVersion = $m[2];
            } elseif (preg_match('/^(.+?)[-_ ](\d+\.\d+(?:\.\d+)?(?:-[a-z0-9.]+)?)(?:\s*-\s*Vintage\s*Story.*)?$/i', $stem, $m)) {
                $slugGuess = $m[1];
                $parsedVersion = $m[2];
            } elseif (preg_match('/^([a-z][a-z0-9 _-]+?)(\d+\.\d+(?:\.\d+)?(?:-[a-z0-9.]+)?)$/i', $stem, $m)) {
                $slugGuess = $m[1];
                $parsedVersion = $m[2];
            }

            $cleanSlug = strtolower(preg_replace('/[^a-z0-9]/i', '', $slugGuess));
            $archiveModId = !empty($archiveInfo['modid']) ? strtolower($archiveInfo['modid']) : null;
            $matchedCatalog = null;

            $cleanArchiveName = !empty($archiveInfo['name'])
                ? strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $archiveInfo['name']))
                : '';

            if ($meta && !empty($meta['modid']) && isset($catalogById[(string) $meta['modid']])) {
                $matchedCatalog = $catalogById[(string) $meta['modid']];
            } elseif ($archiveModId && isset($catalogById[$archiveModId])) {
                $matchedCatalog = $catalogById[$archiveModId];
            } elseif ($cleanArchiveName !== '' && isset($catalogById[$cleanArchiveName])) {
                $matchedCatalog = $catalogById[$cleanArchiveName];
            } elseif ($meta && !empty($meta['modidstr']) && isset($catalogById[strtolower($meta['modidstr'])])) {
                $matchedCatalog = $catalogById[strtolower($meta['modidstr'])];
            } elseif (isset($catalogById[$cleanSlug])) {
                $matchedCatalog = $catalogById[$cleanSlug];
            }

            // Direct /api/mod/{slug} fallback for mods missing from /api/mods summary list
            if (!$matchedCatalog && $checkUpdates) {
                $probeSlug = $archiveModId ?: $cleanSlug;
                if ($probeSlug !== '' && strlen($probeSlug) >= 3 && !str_starts_with($probeSlug, 'expandedfoods_')) {
                    $directCacheKey = "vs_moddb:slug_probe:{$probeSlug}";
                    $probed = Cache::remember($directCacheKey, now()->addHours(24), function () use ($probeSlug) {
                        $det = $this->getModDetails($probeSlug);
                        return is_array($det) && !empty($det['modid']) ? $det : false;
                    });
                    if (is_array($probed)) {
                        $matchedCatalog = $probed;
                    }
                }
            }

            $resolvedModId = $meta['modid'] ?? $matchedCatalog['modid'] ?? null;
            $firstCatalogStr = is_array($matchedCatalog['modidstrs'] ?? null) ? ($matchedCatalog['modidstrs'][0] ?? null) : null;
            $resolvedModIdStr = strtolower((string) ($archiveModId ?? $meta['modidstr'] ?? $firstCatalogStr ?? $cleanSlug));
            $resolvedVersion = (!empty($archiveInfo['version']) ? $archiveInfo['version'] : null)
                ?? ($meta['version'] ?? $parsedVersion);
            $resolvedName = (!empty($archiveInfo['name']) ? $archiveInfo['name'] : null)
                ?? ($meta['name'] ?? $matchedCatalog['name'] ?? trim($slugGuess));
            $resolvedAuthor = $meta['author']
                ?? $matchedCatalog['author']
                ?? (!empty($archiveInfo['authors']) ? implode(', ', $archiveInfo['authors']) : 'Local');
            $resolvedSide = $archiveInfo['side'] ?? strtolower((string) ($matchedCatalog['side'] ?? 'both'));

            $cleanNameKey = strtolower(preg_replace('/[^a-z0-9]/i', '', $resolvedName));
            $configFile = $configMap[$resolvedModIdStr]
                ?? $configMap[$cleanSlug]
                ?? $configMap[$cleanNameKey]
                ?? null;

            if ($resolvedModId) {
                $modIdsToCheck[] = (string) $resolvedModId;
            }

            $mods[] = [
                'id' => $filename,
                'filename' => $filename,
                'enabled' => $enabled,
                'name' => $resolvedName,
                'modid' => $resolvedModId,
                'modidstr' => $resolvedModIdStr,
                'version' => $resolvedVersion,
                'release_id' => $meta['release_id'] ?? null,
                'author' => $resolvedAuthor,
                'side' => $resolvedSide,
                'size' => $size,
                'modified_at' => $modifiedAt,
                'urlalias' => $matchedCatalog['urlalias'] ?? null,
                'config_file' => $configFile,
                'dependencies' => $archiveInfo['dependencies'] ?? [],
                'latest_version' => null,
                'latest_release' => null,
                'has_update' => false,
                'newer_incompatible_version' => null,
                'dep_errors' => [],
            ];
        }

        $depIssues = $this->getDependencyIssues($server, $mods);
        $brokenParents = $depIssues['broken_parents'] ?? [];
        foreach ($mods as &$mod) {
            $idStr = $mod['modidstr'] ?? '';
            if ($idStr !== '' && !empty($brokenParents[$idStr])) {
                $mod['dep_errors'] = $brokenParents[$idStr];
            }
        }
        unset($mod);

        if ($checkUpdates && !empty($modIdsToCheck)) {
            $detailsMap = $this->getModDetailsBulk($modIdsToCheck);

            foreach ($mods as &$mod) {
                $idKey = $mod['modid'] ? (string) $mod['modid'] : null;
                $releases = $idKey ? $this->filterValidReleases($detailsMap[$idKey]['releases'] ?? []) : [];
                if (empty($releases)) {
                    continue;
                }

                $compatibleRelease = $this->findBestCompatibleRelease($releases, $serverVersion);
                $absoluteNewest = $releases[0];

                if (!$compatibleRelease) {
                    $mod['newer_incompatible_version'] = $absoluteNewest['modversion'] ?? null;
                    continue;
                }

                $targetVerRaw = $compatibleRelease['modversion'] ?? null;
                $mod['latest_version'] = $targetVerRaw;
                $mod['latest_release'] = $compatibleRelease;

                $currentVer = ltrim((string) $mod['version'], 'vV');
                $targetVer = ltrim((string) $targetVerRaw, 'vV');

                if ($targetVer !== '' && $currentVer !== '—' && $currentVer !== '') {
                    if ($mod['release_id'] && !empty($compatibleRelease['releaseid'])) {
                        $mod['has_update'] = ((int) $mod['release_id']) !== ((int) $compatibleRelease['releaseid'])
                            && version_compare($currentVer, $targetVer, '<');
                    } else {
                        $mod['has_update'] = version_compare($currentVer, $targetVer, '<');
                    }
                }

                $absVer = ltrim((string) ($absoluteNewest['modversion'] ?? ''), 'vV');
                if ($absVer !== '' && $absVer !== $targetVer && version_compare($targetVer, $absVer, '<')) {
                    $mod['newer_incompatible_version'] = $absoluteNewest['modversion'];
                }
            }
            unset($mod);
        }

        return $mods;
    }

    public function toggleModFile(Server $server, string $filename): string
    {
        if (basename($filename) !== $filename || (!str_ends_with(strtolower($filename), '.zip') && !str_ends_with(strtolower($filename), '.zip.disabled'))) {
            throw new Exception('Invalid mod filename.');
        }

        $folder = $this->getModsFolder($server);
        $isDisabled = str_ends_with(strtolower($filename), '.disabled');
        $newFilename = $isDisabled
            ? substr($filename, 0, -9)
            : $filename . '.disabled';

        app(DaemonFileRepository::class)
            ->setServer($server)
            ->renameFiles($folder, [
                [
                    'from' => $filename,
                    'to' => $newFilename,
                ],
            ]);

        return $newFilename;
    }

    public function deleteModFile(Server $server, string $filename): void
    {
        if (basename($filename) !== $filename || (!str_ends_with(strtolower($filename), '.zip') && !str_ends_with(strtolower($filename), '.zip.disabled'))) {
            throw new Exception('Invalid mod filename.');
        }

        $folder = $this->getModsFolder($server);

        app(DaemonFileRepository::class)
            ->setServer($server)
            ->deleteFiles($folder, [$filename])
            ->throw();

        $this->removeMetadataEntry($server, $folder, $filename);
    }

    public function downloadModRelease(Server $server, array $modSummary, array $release, ?string $replaceFilename = null): string
    {
        $folder = $this->getModsFolder($server);
        $mainFile = $release['mainfile'] ?? null;

        if (!$mainFile) {
            throw new Exception('No downloadable release file found on Mod DB.');
        }

        $url = str_starts_with($mainFile, 'http')
            ? $mainFile
            : 'https://mods.vintagestory.at' . (str_starts_with($mainFile, '/') ? '' : '/') . $mainFile;

        $rawName = $release['filename'] ?? basename(parse_url($url, PHP_URL_PATH) ?: '');
        $safeFilename = basename($rawName);

        if ($safeFilename === '' || !str_ends_with(strtolower($safeFilename), '.zip')) {
            $slug = preg_replace('/[^a-z0-9_-]/i', '', $modSummary['modidstr'] ?? 'mod');
            $ver = preg_replace('/[^a-z0-9._-]/i', '', $release['modversion'] ?? 'latest');
            $safeFilename = "{$slug}-{$ver}.zip";
        }

        app(DaemonFileRepository::class)
            ->setServer($server)
            ->getHttpClient()
            ->timeout(max((int) config('panel.guzzle.timeout'), self::DOWNLOAD_TIMEOUT))
            ->post("/api/servers/{$server->uuid}/files/pull", [
                'url' => $url,
                'root' => $folder,
                'file_name' => $safeFilename,
                'foreground' => true,
            ]);

        if (!$this->fileExists($server, $folder, $safeFilename)) {
            throw new Exception("Download finished but {$folder}/{$safeFilename} was not found.");
        }

        if ($replaceFilename && $replaceFilename !== $safeFilename && basename($replaceFilename) === $replaceFilename) {
            try {
                app(DaemonFileRepository::class)
                    ->setServer($server)
                    ->deleteFiles($folder, [$replaceFilename]);
            } catch (Exception $e) {
                report($e);
            }
        }

        $this->saveMetadataEntry($server, $folder, $safeFilename, [
            'modid' => $modSummary['modid'] ?? null,
            'modidstr' => $modSummary['modidstr'] ?? null,
            'name' => $modSummary['name'] ?? $safeFilename,
            'author' => $modSummary['author'] ?? 'Unknown',
            'version' => $release['modversion'] ?? 'unknown',
            'release_id' => $release['releaseid'] ?? null,
        ], $replaceFilename);

        return $safeFilename;
    }
}
