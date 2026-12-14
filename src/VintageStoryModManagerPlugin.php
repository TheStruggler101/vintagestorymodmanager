<?php

namespace TheStruggler\VintageStoryModManager;

use Filament\Contracts\Plugin;
use Filament\Panel;

class VintageStoryModManagerPlugin implements Plugin
{
    public function getId(): string
    {
        return 'vintagestorymodmanager';
    }

    public function register(Panel $panel): void
    {
        $id = str($panel->getId())->title();

        $panel->discoverPages(
            plugin_path($this->getId(), "src/Filament/$id/Pages"),
            "TheStruggler\\VintageStoryModManager\\Filament\\$id\\Pages"
        );
    }

    public function boot(Panel $panel): void {}
}
