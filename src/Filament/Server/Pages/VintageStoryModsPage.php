<?php

namespace TheStruggler\VintageStoryModManager\Filament\Server\Pages;

use App\Enums\SubuserPermission;
use App\Filament\Server\Resources\Files\Pages\ListFiles;
use App\Models\Server;
use App\Repositories\Daemon\DaemonPowerRepository;
use App\Traits\Filament\BlockAccessInConflict;
use Exception;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Resources\Concerns\HasTabs;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use TheStruggler\VintageStoryModManager\Services\VintageStoryModService;

class VintageStoryModsPage extends Page implements HasTable
{
    use BlockAccessInConflict;
    use HasTabs;
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-packages';
    protected static ?string $slug = 'vintage-story-mods';
    protected static ?int $navigationSort = 30;

    /** @var array<int, array<string, mixed>>|null */
    protected ?array $installedCache = null;

    public static function canAccess(): bool
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $server->loadMissing('egg');

        $eggName = strtolower($server->egg->name ?? '');
        $tags = array_map('strtolower', $server->egg->tags ?? []);

        $isVintageStory = str_contains($eggName, 'vintage')
            || in_array('vintage-story', $tags, true)
            || in_array('vintagestory', $tags, true);

        return parent::canAccess() && $isVintageStory;
    }

    public static function getNavigationLabel(): string
    {
        return 'Vintage Story Mods';
    }

    public function getTitle(): string
    {
        return 'Vintage Story Mods';
    }

    public function mount(): void
    {
        $this->loadDefaultActiveTab();
    }

    protected function canManageMods(): bool
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $user = Auth::user();

        if (!$user) {
            return false;
        }

        if ($user->id === $server->owner_id || ($user->root_admin ?? false)) {
            return true;
        }

        return $user->can(SubuserPermission::FileCreate, $server)
            && $user->can(SubuserPermission::FileUpdate, $server);
    }

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        return [
            'installed' => Tab::make('Installed Mods')
                ->icon('tabler-folder-check'),
            'browse' => Tab::make('Browse Mod DB')
                ->icon('tabler-world-search'),
        ];
    }

    public function updatedActiveTab(): void
    {
        $this->installedCache = null;
        $this->resetTable();
    }

    protected function service(): VintageStoryModService
    {
        return app(VintageStoryModService::class);
    }

    /** @return array<int, array<string, mixed>> */
    protected function getInstalledMods(bool $checkUpdates = true): array
    {
        if ($this->installedCache === null) {
            /** @var Server $server */
            $server = Filament::getTenant();
            $this->installedCache = $this->service()->getInstalledModFiles($server, $checkUpdates);
        }

        return $this->installedCache;
    }

    /**
     * @return array{by_id: array<string, array<string, mixed>>, by_str: array<string, array<string, mixed>>}
     */
    protected function getInstalledLookup(): array
    {
        $byId = [];
        $byStr = [];

        foreach ($this->getInstalledMods(false) as $mod) {
            if (!empty($mod['modid'])) {
                $byId[(string) $mod['modid']] = $mod;
            }
            if (!empty($mod['modidstr'])) {
                $byStr[strtolower((string) $mod['modidstr'])] = $mod;
            }
        }

        return ['by_id' => $byId, 'by_str' => $byStr];
    }

    protected function findInstalledMatch(array $catalogMod): ?array
    {
        $lookup = $this->getInstalledLookup();
        $idKey = !empty($catalogMod['modid']) ? (string) $catalogMod['modid'] : null;
        $strKey = !empty($catalogMod['modidstr']) ? strtolower((string) $catalogMod['modidstr']) : null;

        if ($idKey && isset($lookup['by_id'][$idKey])) {
            return $lookup['by_id'][$idKey];
        }

        if ($strKey && isset($lookup['by_str'][$strKey])) {
            return $lookup['by_str'][$strKey];
        }

        return null;
    }

    protected function refreshState(): void
    {
        $this->installedCache = null;
        $this->js('$wire.$refresh()');
    }

    protected function notifyRestartNeeded(string $title, string $body): void
    {
        Notification::make()
            ->title($title)
            ->body($body . "\nRestart the server to apply mod changes.")
            ->success()
            ->send();
    }

    public function table(Table $table): Table
    {
        $canManage = $this->canManageMods();

        return $table
            ->records(function (?string $search, ?string $sortColumn, ?string $sortDirection, array $filters, int $page) {
                $service = $this->service();
                $dir = $sortDirection === 'desc' ? -1 : 1;

                if ($this->activeTab === 'browse') {
                    /** @var Server $server */
                    $server = Filament::getTenant();
                    $serverVer = $service->getServerGameVersion($server);
                    $serverTag = $service->getServerGameVersionTag($serverVer);

                    $gvFilter = $filters['game_version']['value'] ?? null;
                    $compatibilityFilter = $filters['compatibility']['value'] ?? null;

                    if ($compatibilityFilter === 'compatible' && $serverTag) {
                        $gvFilter = $serverTag['tagid'];
                        $mods = $service->getCatalog($gvFilter);
                    } elseif ($compatibilityFilter === 'compatible') {
                        $mods = [];
                    } elseif ($compatibilityFilter === 'incompatible') {
                        $compatibleIds = [];
                        if ($serverTag) {
                            foreach ($service->getCatalog($serverTag['tagid']) as $compatibleMod) {
                                if (!empty($compatibleMod['modid'])) {
                                    $compatibleIds[(string) $compatibleMod['modid']] = true;
                                }
                            }
                        }
                        $mods = array_values(array_filter(
                            $service->getCatalog(),
                            fn (array $mod) => !isset($compatibleIds[(string) ($mod['modid'] ?? '')])
                        ));
                    } else {
                        $mods = $service->getCatalog($gvFilter);
                    }

                    if ($search) {
                        $q = strtolower($search);
                        $mods = array_values(array_filter($mods, function (array $m) use ($q) {
                            return str_contains(strtolower($m['name'] ?? ''), $q)
                                || str_contains(strtolower($m['summary'] ?? ''), $q)
                                || str_contains(strtolower($m['author'] ?? ''), $q)
                                || str_contains(strtolower($m['modidstr'] ?? ''), $q);
                        }));
                    }

                    $sideFilter = $filters['side']['value'] ?? null;
                    if ($sideFilter) {
                        $mods = array_values(array_filter($mods, fn (array $m) => strtolower($m['side'] ?? '') === $sideFilter));
                    }

                    $installedStateFilter = $filters['installed_state']['value'] ?? null;
                    if ($installedStateFilter === 'installed') {
                        $mods = array_values(array_filter($mods, fn (array $m) => $this->findInstalledMatch($m) !== null));
                    } elseif ($installedStateFilter === 'not_installed') {
                        $mods = array_values(array_filter($mods, fn (array $m) => $this->findInstalledMatch($m) === null));
                    }

                    $col = $sortColumn ?: 'downloads';
                    $sortDir = $sortColumn ? $dir : -1;

                    usort($mods, function (array $a, array $b) use ($col, $sortDir) {
                        return match ($col) {
                            'name' => strcasecmp($a['name'] ?? '', $b['name'] ?? '') * $sortDir,
                            'author' => strcasecmp($a['author'] ?? '', $b['author'] ?? '') * $sortDir,
                            'lastreleased' => strcmp($a['lastreleased'] ?? '', $b['lastreleased'] ?? '') * $sortDir,
                            default => (($a['downloads'] ?? 0) <=> ($b['downloads'] ?? 0)) * $sortDir,
                        };
                    });

                    $perPage = 25;
                    $slice = array_slice($mods, ($page - 1) * $perPage, $perPage);

                    $normalized = array_map(function (array $m) use ($service, $serverVer) {
                        $installed = $this->findInstalledMatch($m);
                        $m['id'] = (string) ($m['modid'] ?? uniqid());
                        $m['logo_url'] = !empty($m['logo'])
                            ? (str_starts_with($m['logo'], 'http') ? $m['logo'] : 'https://mods.vintagestory.at/' . ltrim($m['logo'], '/'))
                            : null;
                        $m['side'] = strtolower(trim((string) ($m['side'] ?? 'both')));
                        $m['is_client_only'] = $m['side'] === 'client';

                        $details = !empty($m['modid']) ? $service->getModDetails($m['modid']) : null;
                        $releases = $service->filterValidReleases($details['releases'] ?? []);
                        $compatibleRelease = $releases ? $service->findBestCompatibleRelease($releases, $serverVer) : null;

                        if (!$serverVer) {
                            $m['compatibility_status'] = 'unknown';
                            $m['compatible_version'] = null;
                        } elseif (empty($releases)) {
                            $m['compatibility_status'] = 'unknown';
                            $m['compatible_version'] = null;
                        } elseif ($compatibleRelease) {
                            $m['compatibility_status'] = 'compatible';
                            $m['compatible_version'] = $compatibleRelease['modversion'] ?? null;
                        } else {
                            $m['compatibility_status'] = 'incompatible';
                            $m['compatible_version'] = null;
                        }

                        $m['installed_version'] = $installed['version'] ?? null;
                        $m['installed_filename'] = $installed['filename'] ?? null;
                        return $m;
                    }, $slice);

                    return new LengthAwarePaginator($normalized, count($mods), $perPage, $page);
                }

                // Default tab: Installed Mods
                $installed = $this->getInstalledMods(true);

                if ($search) {
                    $q = strtolower($search);
                    $installed = array_values(array_filter($installed, function (array $m) use ($q) {
                        return str_contains(strtolower($m['name'] ?? ''), $q)
                            || str_contains(strtolower($m['filename'] ?? ''), $q)
                            || str_contains(strtolower($m['author'] ?? ''), $q);
                    }));
                }

                $statusFilter = $filters['status']['value'] ?? null;
                if ($statusFilter === 'enabled') {
                    $installed = array_values(array_filter($installed, fn (array $m) => $m['enabled'] === true));
                } elseif ($statusFilter === 'disabled') {
                    $installed = array_values(array_filter($installed, fn (array $m) => $m['enabled'] === false));
                } elseif ($statusFilter === 'updates') {
                    $installed = array_values(array_filter($installed, fn (array $m) => ($m['has_update'] ?? false) === true));
                } elseif ($statusFilter === 'dep_errors') {
                    $installed = array_values(array_filter($installed, fn (array $m) => !empty($m['dep_errors'])));
                } elseif ($statusFilter === 'client_only') {
                    $installed = array_values(array_filter($installed, fn (array $m) => strtolower((string) ($m['side'] ?? '')) === 'client'));
                }

                $statusRank = static function (array $m): int {
                    if (!empty($m['dep_errors'])) {
                        return 1; // Dep Error
                    }
                    if (!($m['enabled'] ?? true)) {
                        return 2; // Disabled
                    }
                    if (strtolower((string) ($m['side'] ?? '')) === 'client') {
                        return 3; // Client-only
                    }
                    return 4; // Enabled
                };

                $updateRank = static function (array $m): int {
                    if ($m['has_update'] ?? false) {
                        return 1; // Update available
                    }
                    if (!empty($m['latest_version'])) {
                        return 2; // Up to date
                    }
                    return 3; // Local only
                };

                $col = $sortColumn ?: 'name';
                usort($installed, function (array $a, array $b) use ($col, $dir, $statusRank, $updateRank) {
                    $cmp = match ($col) {
                        'filename' => strcasecmp($a['filename'], $b['filename']),
                        'author' => strcasecmp($a['author'], $b['author']),
                        'version' => version_compare(ltrim((string) $a['version'], 'vV'), ltrim((string) $b['version'], 'vV')),
                        'size' => ($a['size'] <=> $b['size']),
                        'enabled' => ($statusRank($a) <=> $statusRank($b)),
                        'has_update' => ($updateRank($a) <=> $updateRank($b)),
                        default => strcasecmp($a['name'], $b['name']),
                    };

                    // Tie-break alphabetically by mod name so grouped statuses stay ordered
                    return $cmp !== 0 ? ($cmp * $dir) : strcasecmp($a['name'], $b['name']);
                });

                $perPage = 50;
                $slice = array_slice($installed, ($page - 1) * $perPage, $perPage);

                return new LengthAwarePaginator($slice, count($installed), $perPage, $page);
            })
            ->paginated([25, 50])
            ->columns([
                ImageColumn::make('logo_url')
                    ->label('')
                    ->size(36)
                    ->visible(fn () => $this->activeTab === 'browse'),
                TextColumn::make('name')
                    ->label('Mod Name')
                    ->searchable()
                    ->sortable()
                    ->wrap()
                    ->url(function (array $record) {
                        if ($this->activeTab !== 'browse' && empty($record['urlalias']) && empty($record['modid'])) {
                            return null;
                        }
                        $slug = !empty($record['urlalias']) ? $record['urlalias'] : ($record['modid'] ?? '');
                        return $slug ? "https://mods.vintagestory.at/{$slug}" : null;
                    }, true)
                    ->description(function (array $record) {
                        if ($this->activeTab === 'browse') {
                            return str($record['summary'] ?? '')->limit(95);
                        }
                        if (!empty($record['dep_errors'])) {
                            return 'Dependency issue: ' . implode('; ', $record['dep_errors']);
                        }
                        return $record['filename'] ?? '';
                    }),

                TextColumn::make('installed_version')
                    ->label('Library')
                    ->badge()
                    ->formatStateUsing(fn ($state) => $state ? "Installed (v{$state})" : 'Not Installed')
                    ->color(fn ($state) => $state ? 'success' : 'gray')
                    ->visible(fn () => $this->activeTab === 'browse'),

                TextColumn::make('version')
                    ->label('Version')
                    ->sortable()
                    ->badge()
                    ->color('info')
                    ->visible(fn () => $this->activeTab !== 'browse'),
                TextColumn::make('has_update')
                    ->label('Update')
                    ->sortable()
                    ->badge()
                    ->formatStateUsing(function ($state, array $record) {
                        if ($state) {
                            return 'Update: v' . ($record['latest_version'] ?? 'new');
                        }
                        if (!empty($record['newer_incompatible_version'])) {
                            return 'Up to date (v' . $record['newer_incompatible_version'] . ' for newer VS)';
                        }
                        return !empty($record['latest_version']) ? 'Up to date' : 'Local only';
                    })
                    ->color(fn ($state, array $record) => $state
                        ? 'warning'
                        : (!empty($record['latest_version']) ? 'success' : 'gray'))
                    ->visible(fn () => $this->activeTab !== 'browse'),
                TextColumn::make('enabled')
                    ->label('Status')
                    ->sortable()
                    ->badge()
                    ->formatStateUsing(function ($state, array $record) {
                        if (!empty($record['dep_errors'])) {
                            return 'Dep Error';
                        }
                        if (strtolower((string) ($record['side'] ?? '')) === 'client') {
                            return $state ? 'Enabled (Client-only)' : 'Disabled (Client-only)';
                        }
                        return $state ? 'Enabled' : 'Disabled';
                    })
                    ->color(function ($state, array $record) {
                        if (!empty($record['dep_errors'])) {
                            return 'danger';
                        }
                        if (strtolower((string) ($record['side'] ?? '')) === 'client') {
                            return 'warning';
                        }
                        return $state ? 'success' : 'warning';
                    })
                    ->visible(fn () => $this->activeTab !== 'browse'),
                TextColumn::make('author')
                    ->label('Author')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('size')
                    ->label('Size')
                    ->sortable()
                    ->formatStateUsing(fn ($state) => number_format(((int) $state) / 1048576, 2) . ' MB')
                    ->toggleable()
                    ->visible(fn () => $this->activeTab !== 'browse'),

                TextColumn::make('side')
                    ->label('Side')
                    ->badge()
                    ->color(fn ($state) => strtolower((string) $state) === 'client' ? 'warning' : 'gray')
                    ->toggleable()
                    ->visible(fn () => $this->activeTab === 'browse'),
                TextColumn::make('downloads')
                    ->label('Downloads')
                    ->numeric()
                    ->sortable()
                    ->toggleable()
                    ->visible(fn () => $this->activeTab === 'browse'),
                TextColumn::make('lastreleased')
                    ->label('Updated')
                    ->sortable()
                    ->formatStateUsing(fn ($state) => $state ? Carbon::parse($state)->diffForHumans() : '')
                    ->toggleable()
                    ->visible(fn () => $this->activeTab === 'browse'),
                TextColumn::make('compatibility_status')
                    ->label('Compatibility')
                    ->badge()
                    ->formatStateUsing(function ($state, array $record) {
                        if ($state === 'compatible') {
                            return 'Compatible' . (!empty($record['compatible_version']) ? ' · v' . $record['compatible_version'] : '');
                        }
                        if ($state === 'incompatible') {
                            return 'Warning · Not compatible';
                        }
                        return 'Compatibility unknown';
                    })
                    ->color(fn ($state) => match ($state) {
                        'compatible' => 'success',
                        'incompatible' => 'danger',
                        default => 'gray',
                    })
                    ->toggleable()
                    ->visible(fn () => $this->activeTab === 'browse'),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label('Status')
                    ->options([
                        'enabled' => 'Enabled',
                        'disabled' => 'Disabled',
                        'updates' => 'Update Available',
                        'dep_errors' => 'Dependency Error',
                        'client_only' => 'Client-Only Mods',
                    ])
                    ->visible(fn () => $this->activeTab !== 'browse'),

                SelectFilter::make('game_version')
                    ->label('Game Version')
                    ->searchable()
                    ->options(fn () => $this->service()->getGameVersions())
                    ->visible(fn () => $this->activeTab === 'browse'),
                SelectFilter::make('installed_state')
                    ->label('Install State')
                    ->options([
                        'installed' => 'Already Installed',
                        'not_installed' => 'Not Installed',
                    ])
                    ->visible(fn () => $this->activeTab === 'browse'),
                SelectFilter::make('side')
                    ->label('Side')
                    ->options([
                        'both' => 'Both (Client & Server)',
                        'server' => 'Server Only',
                        'client' => 'Client Only',
                    ])
                    ->visible(fn () => $this->activeTab === 'browse'),
                SelectFilter::make('compatibility')
                    ->label('Compatibility')
                    ->options([
                        'compatible' => 'Compatible with Server',
                        'incompatible' => 'Not Compatible with Server',
                    ])
                    ->visible(fn () => $this->activeTab === 'browse'),
            ])
            ->recordActions([
                // Quick JSON Config Editor for /data/ModConfig/<mod>.json
                Action::make('edit_config')
                    ->iconButton()
                    ->icon('tabler-settings')
                    ->color('gray')
                    ->tooltip(fn (array $record) => 'Edit Config (' . ($record['config_file'] ?? '') . ')')
                    ->visible(fn (array $record) => $canManage && $this->activeTab !== 'browse' && !empty($record['config_file']))
                    ->modalHeading(fn (array $record) => 'ModConfig / ' . ($record['config_file'] ?? 'config.json'))
                    ->fillForm(function (array $record) {
                        /** @var Server $server */
                        $server = Filament::getTenant();
                        return [
                            'config_json' => $this->service()->readModConfigContent($server, $record['config_file']),
                        ];
                    })
                    ->schema([
                        Textarea::make('config_json')
                            ->label('Configuration JSON')
                            ->rows(18)
                            ->required()
                            ->extraAttributes(['style' => 'font-family: monospace;']),
                    ])
                    ->action(function (array $record, array $data) {
                        try {
                            /** @var Server $server */
                            $server = Filament::getTenant();
                            $this->service()->saveModConfigContent($server, $record['config_file'], $data['config_json']);
                            $this->notifyRestartNeeded('Saved ' . $record['config_file'], 'Configuration updated.');
                        } catch (Exception $e) {
                            Notification::make()
                                ->title('Failed to save config')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                // Version Picker Modal
                Action::make('versions')
                    ->iconButton()
                    ->icon('tabler-list')
                    ->color('info')
                    ->tooltip('Pick Release Version')
                    ->visible(fn (array $record) => !empty($record['modid']))
                    ->modalHeading(fn (array $record) => ($record['name'] ?? 'Mod') . ' — Releases')
                    ->modalSubmitAction(false)
                    ->schema(function (array $record) use ($canManage) {
                        /** @var Server $server */
                        $server = Filament::getTenant();
                        $serverVer = $this->service()->getServerGameVersion($server);
                        $details = $this->service()->getModDetails($record['modid']);
                        $releases = $this->service()->filterValidReleases($details['releases'] ?? []);

                        if (empty($releases)) {
                            return [
                                TextEntry::make('empty')
                                    ->label('')
                                    ->state('No active releases found on Mod DB.'),
                            ];
                        }

                        $installedMatch = $this->activeTab === 'browse'
                            ? $this->findInstalledMatch($record)
                            : $record;

                        $installedVersion = $installedMatch['version'] ?? null;
                        $installedFilename = $installedMatch['filename'] ?? null;

                        $sections = [];
                        foreach ($releases as $idx => $rel) {
                            $modVer = $rel['modversion'] ?? 'unknown';
                            $gameVers = !empty($rel['tags']) && is_array($rel['tags'])
                                ? implode(', ', $rel['tags'])
                                : 'Any';
                            $created = !empty($rel['created'])
                                ? Carbon::parse($rel['created'])->diffForHumans()
                                : '';
                            $downloads = $rel['downloads'] ?? 0;

                            $isCompatible = $this->service()->isReleaseCompatibleWithServer($rel, $serverVer);
                            $compatLabel = $serverVer
                                ? ($isCompatible ? " • Compatible with {$serverVer}" : " • Built for different VS version")
                                : '';

                            $isCurrent = $installedVersion !== null
                                && ltrim((string) $installedVersion, 'vV') === ltrim((string) $modVer, 'vV');

                            if ($isCurrent) {
                                $headerAction = Action::make("installed_ver_{$idx}")
                                    ->label('Installed')
                                    ->icon('tabler-check')
                                    ->color('success')
                                    ->disabled();
                            } else {
                                $headerAction = Action::make("install_ver_{$idx}")
                                    ->label($installedFilename ? 'Switch to v' . $modVer : 'Install v' . $modVer)
                                    ->icon('tabler-download')
                                    ->color($isCompatible ? 'primary' : 'warning')
                                    ->visible($canManage)
                                    ->action(function () use ($record, $details, $rel, $installedFilename) {
                                        try {
                                            /** @var Server $server */
                                            $server = Filament::getTenant();
                                            $modPayload = [
                                                'modid' => $record['modid'],
                                                'modidstr' => $details['modidstr'] ?? $record['modidstr'] ?? null,
                                                'name' => $details['name'] ?? $record['name'],
                                                'author' => $details['author'] ?? $record['author'] ?? 'Unknown',
                                            ];

                                            $savedAs = $this->service()->downloadModRelease($server, $modPayload, $rel, $installedFilename);
                                            $this->refreshState();
                                            $this->notifyRestartNeeded(
                                                'Installed ' . $modPayload['name'],
                                                "Saved {$savedAs} (v" . ($rel['modversion'] ?? '?') . ")"
                                            );
                                        } catch (Exception $e) {
                                            report($e);
                                            Notification::make()
                                                ->title('Install failed')
                                                ->body($e->getMessage())
                                                ->danger()
                                                ->send();
                                        }
                                    });
                            }

                            $sections[] = Section::make("v{$modVer} — VS: {$gameVers}")
                                ->description("Released {$created} • {$downloads} downloads{$compatLabel}")
                                ->headerActions([$headerAction])
                                ->icon($isCurrent ? 'tabler-check' : ($isCompatible ? null : 'tabler-alert-triangle'))
                                ->iconColor($isCurrent ? 'success' : ($isCompatible ? null : 'warning'))
                                ->compact();
                        }

                        return $sections;
                    }),

                // Installed tab: Single-mod compatible update
                Action::make('update_mod')
                    ->iconButton()
                    ->icon('tabler-refresh')
                    ->color('warning')
                    ->tooltip(fn (array $record) => 'Update to compatible v' . ($record['latest_version'] ?? 'latest'))
                    ->visible(fn (array $record) => $canManage && $this->activeTab !== 'browse' && ($record['has_update'] ?? false) === true)
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record) => 'Update ' . ($record['name'] ?? 'Mod'))
                    ->modalDescription(fn (array $record) => "Upgrade from v{$record['version']} to v{$record['latest_version']}? The old zip file ({$record['filename']}) will be replaced.")
                    ->action(function (array $record) {
                        try {
                            /** @var Server $server */
                            $server = Filament::getTenant();
                            $targetRelease = $record['latest_release'] ?? null;

                            if (!$targetRelease) {
                                $details = $this->service()->getModDetails($record['modid']);
                                $serverVer = $this->service()->getServerGameVersion($server);
                                $targetRelease = $this->service()->findBestCompatibleRelease($details['releases'] ?? [], $serverVer);
                            }

                            if (!$targetRelease) {
                                throw new Exception('No compatible release found for your server version.');
                            }

                            $savedAs = $this->service()->downloadModRelease($server, $record, $targetRelease, $record['filename']);
                            $this->refreshState();
                            $this->notifyRestartNeeded(
                                'Updated ' . ($record['name'] ?? 'Mod'),
                                "Updated to {$savedAs} (v" . ($targetRelease['modversion'] ?? '?') . ")"
                            );
                        } catch (Exception $e) {
                            report($e);
                            Notification::make()
                                ->title('Update failed')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                // Installed tab: Enable / Disable toggle
                Action::make('toggle')
                    ->iconButton()
                    ->icon(fn (array $record) => ($record['enabled'] ?? true) ? 'tabler-player-pause' : 'tabler-player-play')
                    ->color(fn (array $record) => ($record['enabled'] ?? true) ? 'warning' : 'success')
                    ->tooltip(fn (array $record) => ($record['enabled'] ?? true) ? 'Disable Mod' : 'Enable Mod')
                    ->visible(fn () => $canManage && $this->activeTab !== 'browse')
                    ->action(function (array $record) {
                        try {
                            /** @var Server $server */
                            $server = Filament::getTenant();
                            $newName = $this->service()->toggleModFile($server, $record['filename']);
                            $this->refreshState();
                            $this->notifyRestartNeeded('Mod toggled', "Renamed to {$newName}");
                        } catch (Exception $e) {
                            Notification::make()
                                ->title('Failed to toggle mod')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                // Installed tab: Delete mod
                Action::make('delete')
                    ->iconButton()
                    ->icon('tabler-trash')
                    ->color('danger')
                    ->tooltip('Delete Mod')
                    ->requiresConfirmation()
                    ->visible(fn () => $canManage && $this->activeTab !== 'browse')
                    ->action(function (array $record) {
                        try {
                            /** @var Server $server */
                            $server = Filament::getTenant();
                            $this->service()->deleteModFile($server, $record['filename']);
                            $this->refreshState();
                            $this->notifyRestartNeeded('Mod deleted', $record['filename']);
                        } catch (Exception $e) {
                            Notification::make()
                                ->title('Failed to delete mod')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                // Browse Mod DB: Quick Install Latest Compatible Release
                Action::make('install_latest')
                    ->iconButton()
                    ->icon('tabler-download')
                    ->color('success')
                    ->tooltip('Install Latest Compatible Release')
                    ->visible(fn (array $record) => $canManage
                        && $this->activeTab === 'browse'
                        && empty($record['installed_version'])
                        && !($record['is_client_only'] ?? false))
                    ->action(function (array $record) {
                        try {
                            /** @var Server $server */
                            $server = Filament::getTenant();
                            $details = $this->service()->getModDetails($record['modid']);
                            $releases = $this->service()->filterValidReleases($details['releases'] ?? []);

                            if (empty($releases)) {
                                throw new Exception('No active releases found for this mod.');
                            }

                            $serverVer = $this->service()->getServerGameVersion($server);
                            $bestRelease = $this->service()->findBestCompatibleRelease($releases, $serverVer);

                            if (!$bestRelease) {
                                throw new Exception("No release tagged for Vintage Story {$serverVer}. Click the Versions list icon to pick one manually.");
                            }

                            $savedAs = $this->service()->downloadModRelease($server, $record, $bestRelease);
                            $this->refreshState();
                            $this->notifyRestartNeeded(
                                'Installed ' . ($record['name'] ?? 'Mod'),
                                "Saved {$savedAs} (v" . ($bestRelease['modversion'] ?? '?') . ")"
                            );
                        } catch (Exception $e) {
                            report($e);
                            Notification::make()
                                ->title('Install failed')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                // Browse Mod DB: Client-only mods require an explicit warning.
                Action::make('install_client_only')
                    ->iconButton()
                    ->icon('tabler-download')
                    ->color('warning')
                    ->tooltip('Install Client-Only Mod (not usually needed on servers)')
                    ->requiresConfirmation()
                    ->modalHeading('Client-Only Mod Warning')
                    ->modalDescription('This mod is tagged as Client-Only on Mod DB. Dedicated servers usually do not need client mods and may log errors. Install anyway?')
                    ->visible(fn (array $record) => $canManage
                        && $this->activeTab === 'browse'
                        && empty($record['installed_version'])
                        && ($record['is_client_only'] ?? false))
                    ->action(function (array $record) {
                        try {
                            /** @var Server $server */
                            $server = Filament::getTenant();
                            $details = $this->service()->getModDetails($record['modid']);
                            $releases = $this->service()->filterValidReleases($details['releases'] ?? []);

                            if (empty($releases)) {
                                throw new Exception('No active releases found for this mod.');
                            }

                            $serverVer = $this->service()->getServerGameVersion($server);
                            $bestRelease = $this->service()->findBestCompatibleRelease($releases, $serverVer);

                            if (!$bestRelease) {
                                throw new Exception("No release tagged for Vintage Story {$serverVer}. Click the Versions list icon to pick one manually.");
                            }

                            $savedAs = $this->service()->downloadModRelease($server, $record, $bestRelease);
                            $this->refreshState();
                            $this->notifyRestartNeeded(
                                'Installed ' . ($record['name'] ?? 'Mod'),
                                "Saved {$savedAs} (v" . ($bestRelease['modversion'] ?? '?') . ")"
                            );
                        } catch (Exception $e) {
                            report($e);
                            Notification::make()
                                ->title('Install failed')
                                ->body($e->getMessage())
                                ->danger()
                                ->send();
                        }
                    }),

                Action::make('already_installed')
                    ->iconButton()
                    ->icon('tabler-check')
                    ->color('success')
                    ->tooltip(fn (array $record) => 'Already installed (v' . ($record['installed_version'] ?? '?') . ') — click Versions icon to change')
                    ->disabled()
                    ->visible(fn (array $record) => $this->activeTab === 'browse' && !empty($record['installed_version'])),
            ]);
    }

    protected function getHeaderActions(): array
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $canManage = $this->canManageMods();
        $installedMods = $this->getInstalledMods(true);
        $issues = $this->service()->getDependencyIssues($server, $installedMods);
        $missing = $issues['missing'] ?? [];
        $updatableCount = count(array_filter($installedMods, fn (array $m) => ($m['has_update'] ?? false) === true));
        $folder = $this->service()->getModsFolder($server);

        $actions = [];

        if ($canManage && !empty($missing)) {
            $summaryList = array_map(
                fn (array $item) => "{$item['dep_modid']}@{$item['required_version']} (needed by " . implode(', ', $item['required_by']) . ')',
                $missing
            );

            $actions[] = Action::make('fix_dependencies')
                ->label('Fix Dependencies (' . count($missing) . ')')
                ->icon('tabler-wand')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Install / Update Missing Dependencies')
                ->modalDescription("Detected missing/outdated dependencies (chained dependencies will also be resolved):\n• " . implode("\n• ", $summaryList))
                ->action(function () use ($server) {
                    $result = $this->service()->resolveMissingDependencies($server);
                    $this->refreshState();

                    if (!empty($result['installed'])) {
                        $this->notifyRestartNeeded(
                            'Dependencies resolved',
                            implode("\n", $result['installed'])
                        );
                    }

                    if (!empty($result['failed'])) {
                        Notification::make()
                            ->title('Some dependencies could not be resolved')
                            ->body(implode("\n", $result['failed']))
                            ->danger()
                            ->send();
                    }
                });
        }

        if ($canManage && $updatableCount >= 2) {
            $actions[] = Action::make('update_all')
                ->label("Update All ({$updatableCount})")
                ->icon('tabler-refresh')
                ->color('warning')
                ->requiresConfirmation()
                ->modalHeading("Update All {$updatableCount} Compatible Mods")
                ->modalDescription('Download the latest server-compatible release for every outdated mod and replace old zip archives?')
                ->action(function () use ($server) {
                    $result = $this->service()->updateAllCompatibleMods($server);
                    $this->refreshState();

                    if (!empty($result['updated'])) {
                        $this->notifyRestartNeeded(
                            'Updated ' . count($result['updated']) . ' mod(s)',
                            implode("\n", $result['updated'])
                        );
                    }

                    if (!empty($result['failed'])) {
                        Notification::make()
                            ->title('Some updates failed')
                            ->body(implode("\n", $result['failed']))
                            ->danger()
                            ->send();
                    }
                });
        }

        $actions[] = Action::make('sync_moddb')
            ->label('Sync Mod DB')
            ->icon('tabler-cloud-download')
            ->color('gray')
            ->action(function () use ($server) {
                $this->service()->clearApiCaches($server);
                $this->refreshState();
                Notification::make()
                    ->title('Mod DB cache refreshed')
                    ->success()
                    ->send();
            });

        $actions[] = Action::make('export_modpack')
            ->label('Export')
            ->icon('tabler-file-export')
            ->color('gray')
            ->modalHeading('Export Modpack Profile (JSON)')
            ->modalSubmitAction(false)
            ->schema(fn () => [
                Textarea::make('json')
                    ->label('Copy this JSON to share or back up your mod list')
                    ->default($this->service()->exportModpackJson($server))
                    ->rows(16)
                    ->extraAttributes(['style' => 'font-family: monospace;']),
            ]);

        if ($canManage) {
            $actions[] = Action::make('import_modpack')
                ->label('Import')
                ->icon('tabler-file-import')
                ->color('gray')
                ->modalHeading('Import Modpack Profile (JSON)')
                ->schema([
                    Textarea::make('json')
                        ->label('Paste exported modpack JSON')
                        ->rows(14)
                        ->required()
                        ->extraAttributes(['style' => 'font-family: monospace;']),
                ])
                ->action(function (array $data) use ($server) {
                    try {
                        $res = $this->service()->importModpackJson($server, $data['json']);
                        $this->refreshState();
                        $this->notifyRestartNeeded(
                            'Modpack import finished',
                            'Installed: ' . count($res['installed']) . ' • Already present: ' . $res['skipped']
                        );
                    } catch (Exception $e) {
                        Notification::make()
                            ->title('Import failed')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                });

            $actions[] = Action::make('restart_server')
                ->label('Restart Server')
                ->icon('tabler-power')
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('Restart Vintage Story Server?')
                ->modalDescription('Restarting applies newly installed, updated, or toggled mods.')
                ->action(function () use ($server) {
                    try {
                        app(DaemonPowerRepository::class)->setServer($server)->send('restart');
                        Notification::make()
                            ->title('Server restart signal sent')
                            ->success()
                            ->send();
                    } catch (Exception $e) {
                        Notification::make()
                            ->title('Failed to restart server')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                    }
                });
        }

        $actions[] = Action::make('open_folder')
            ->label('Mods Folder')
            ->icon('tabler-folder-open')
            ->color('gray')
            ->url(fn () => ListFiles::getUrl(['path' => $folder]), true);

        return $actions;
    }

    public function content(Schema $schema): Schema
    {
        /** @var Server $server */
        $server = Filament::getTenant();
        $installedMods = $this->getInstalledMods(true);
        $issues = $this->service()->getDependencyIssues($server, $installedMods);
        $missingCount = count($issues['missing'] ?? []);

        return $schema
            ->components([
                Grid::make(3)
                    ->schema([
                        TextEntry::make('server_version')
                            ->label('Detected Server Version')
                            ->state(fn () => $this->service()->getServerGameVersion($server) ?? 'Auto (set VERSION in Startup to lock)')
                            ->badge()
                            ->color('info'),
                        TextEntry::make('mods_folder')
                            ->label('Mods Path')
                            ->state(fn () => $this->service()->getModsFolder($server))
                            ->badge()
                            ->color('gray'),
                        TextEntry::make('dep_health')
                            ->label('Dependency Health')
                            ->state(fn () => $missingCount > 0
                                ? "{$missingCount} unresolved (click Fix Dependencies above)"
                                : 'All dependencies satisfied')
                            ->badge()
                            ->color($missingCount > 0 ? 'danger' : 'success'),
                    ]),
                $this->getTabsContentComponent(),
                EmbeddedTable::make(),
            ]);
    }
}
