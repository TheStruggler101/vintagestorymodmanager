# Vintage Story Mod Manager for Pelican Panel

A Filament v4 server plugin for Pelican Panel 1.0 that lets you browse, install, update, toggle, and configure Vintage Story mods directly from `mods.vintagestory.at`.

## Features
- **Mod DB Catalog Browser:** Search and filter by Vintage Story game version, side (`both` / `server` / `client`), and install status.
- **Version-Locked Updates:** Detects your server's Vintage Story version and upgrades mods (individually or in bulk) to the latest compatible release without pulling builds meant for newer game branches.
- **Preemptive Dependency Resolution:** Inspects internal `modinfo.json` files (with `server-main.log` parsing as a failsafe) to flag missing or outdated libraries and resolve chained dependencies in one click.
- **ModConfig Quick-Editor:** Edit and validate JSON configuration files in `/data/ModConfig` directly from the Installed Mods table.
- **Modpack Export / Import:** Export portable JSON snapshots of your mod list and batch-import them onto other servers.

## Credits & Transparency
- Architectural pattern and Pelican file-repository structure inspired by [boy132](https://github.com/boy132)'s Pelican server plugins.
- Built and iterated with AI assistance (Google Gemini) and tested on a live dedicated Vintage Story server.
