# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

`cogapp/craft-storiiies`: a Craft CMS 5 plugin that adds a **Storiiies** field for authoring annotated stories on one image, and publishes each as a IIIF Presentation 3 manifest for [StoriiiesViewer](https://github.com/CogappLabs/StoriiiesViewer) or any IIIF viewer. Public repo: `CogappLabs/craft-storiiies`. Behaviour, URLs and manifest shape are documented in `README.md`; keep it in step with the code.

## Development setup

There is no DDEV project in this repo. It is developed inside the testbed at `~/git/craft5-ddev-plugin-dev` (branch `storiiies`), which bind-mounts this repo at `/var/www/html/craft-storiiies` (`.ddev/docker-compose.craft-storiiies.yaml`) and installs it from a Composer path repository, so edits are live. Run every tool in that container, never on the host (host Node lacks the Linux binaries in `node_modules`):

```bash
cd ~/git/craft5-ddev-plugin-dev
ddev exec --dir /var/www/html/craft-storiiies <command>
```

| Command | What it does |
| --- | --- |
| `npm run build` | Build the editor into `src/web/assets/field/dist` (commit the result) |
| `npm run lint` / `npm run lint:fix` | Biome |
| `npm run typecheck` | `tsc --noEmit` |
| `npm test` | Vitest, for the editor's pure helpers (`rect.ts`, `youtube.ts`) |
| `composer check-cs` / `composer fix-cs` | ECS (Craft CMS 4 set) |
| `composer phpstan` | PHPStan level 8 |
| `composer test` | PHPUnit; one test: `vendor/bin/phpunit --filter testName` |

Lefthook runs Biome, the type check and ECS on commit, through the testbed's DDEV container (`lefthook.yml`), so the testbed must be running. CI (`.github/workflows/ci.yml`) runs ECS, PHPStan, PHPUnit, Biome, the type check, Vitest and the build, then fails if the built `dist` differs from what's committed.

Testbed demo content: `scripts/seed-storiiies-demo.php` in the testbed (gitignored) creates "Göttingen Marktplatz (IIIF demo)" on an external IIIF image and "Dunluce Castle (tiled asset demo)" on a 6000px asset; run it with `ddev craft exec "return require 'scripts/seed-storiiies-demo.php';"`. `scripts/add-storiiies-matrix.php` adds the `/storiiies-demo` single with stories in a Matrix field, and `scripts/use-storiiies-tile-fs.php` points the field's tiles at a Local filesystem under `web/storiiies-tiles`. Tiles need the queue run: `ddev craft queue/run`. Front-end pages: `/places/<slug>`, `/storiiies` and `/storiiies-demo`.

## Architecture

**Field value.** `models/Story.php` is the field value. It is stored as one JSON column (`StoriiiesField::dbType()`), and `Story::fromArray()` is the only way data comes in: it sanitises everything posted from the editor or read from the DB (unknown enum values fall back to defaults, IDs are cast, malformed annotations are dropped). `toStorage()` is its inverse, and `types.ts` mirrors that shape for the editor. Change all three together, and extend `tests/unit/StoryTest.php`. Annotations hold image and audio **asset IDs**, not URLs; `Story::getMediaAssets()` loads them in one query.

**Editor.** In the CP the editor never uses the tiles: it shows an asset through `StoriiiesField::assetPreview()` (a browser-safe copy capped at 4096px, declared to OpenSeadragon at the asset's real size as a one-level `legacy-image-pyramid`, so coordinates stay in original pixels), fetched for a newly chosen asset from `EditorController::actionAsset`. `StoriiiesField::inputHtml()` renders a hidden input (the real form value, JSON) plus an empty div, and registers `window.StoriiiesField.mount(selector, props)`. The React app (`src/web/assets/field/src`) keeps the hidden input in sync and fires a bubbling `change` event so Craft's draft autosave notices. `Viewer.tsx` is OpenSeadragon with an SVG overlay in image coordinates; drags and key nudges move SVG nodes directly (`geometry.ts` `drawRect`) and only commit to React state on release. Pointer maths goes through `windowToImage`, which measures from the viewer element because the CP page scrolls. Vite builds it as one IIFE (`StoriiiesField`); `dist/` is committed so Composer installs need no build step.

**Field settings.** `volumes` (UIDs, or `*`) limits the asset modals through their `sources` option and is checked on save; `tilesFs` is a filesystem handle, empty for local storage. Both live on the field, so different fields can publish the same asset to different places.

**CP look.** The editor uses Craft's own markup and classes (element chips `chip small element`, `btn dashed add icon`, `field`/`heading`/`instructions`, `lightswitch`, `radio-group`) and CP CSS variables, so it follows Craft's styles and dark mode. Avoid class names Craft already styles: `.sel` turned selected cards dark, hence `is-selected`.

**Public endpoints** (site URL rules in `Storiiies.php`, anonymous controllers):

- `ManifestController` builds the manifest. The URL uses the canonical element's UID (`Story::getManifestUrl()`); anything that isn't the live element (drafts, provisional drafts, revisions, Matrix entries edited inside an owner's draft) adds `elementId`, which only loads for users who can view it. Without it, the element and every owner above it must be live (`ManifestController::isPublic`). Live manifests are cached for a minute, drafts are `private, no-store`, and a missing field handle is a 404. StoriiiesViewer ignores `Image` bodies, so annotation images go inline as `<img>` in a `text/html` `TextualBody`; audio becomes `Sound` bodies; YouTube becomes a `Video` body on the youtube-nocookie embed URL with the IIIF/iiif-av#27 service profile. Volume URLs can be root-relative, so media URLs go through `TileStore::absoluteUrl()`, which joins them to the site's host, not its base path. Image transforms in the manifest are never generated on the request.
- **Tiles** are IIIF Image API 3 **level 0**, published as static files. `iiif/TileGrid::files()` lists every file under the exact path OpenSeadragon builds for an Image API 3 service (`{x},{y},{w},{h}/{w},{h}`, `full/{w},{h}`, and `full`/`max` where the region or size is the whole image); the unit tests pin those paths. `jobs/GenerateTiles` cuts them into a local temp dir, decoding the original once and resizing each level from the one before, then `iiif/TileStore::publish()` puts them in place: renamed into `storage/storiiies/tiles/{assetId}/{version}`, or uploaded to the field's **Tile filesystem** under `{assetId}/{version}` with a static `info.json` written last. The version is the asset's modified time. `IiifController` serves local tiles by mapping a validated region and size to a file, never touching the DB or resizing; filesystem tiles are fetched straight from its public URL, which `TileStore::serviceUrl()` makes absolute because the queue often runs from the console. The manifest answers 503 with `Retry-After` until the job has run.
- **Serving and failures.** `TileStore::servingVersion()` serves the current version once ready, otherwise the last published one if it has the same size, so replacing a file doesn't take stories offline. What was published where (version and size per target) is a cache record (`published`), which also saves remote checks; without it, clean-up checks every target. A failed job sets a flag for an hour, during which the manifest 404s instead of re-queueing; older versions only are deleted on publish, so a slow job can't remove a newer one; killed runs' temp folders are swept on the next local publish. `craft storiiies/tiles/clear --target=<local|handle>` empties a target after a field moves off it.
- **When tiles are made or removed.** `StoriiiesField::afterElementSave()` queues them when the field is dirty and the image passes `allowsAsset()` and the user can view it (drafts skip validation, and tiles are public); `Assets::EVENT_AFTER_REPLACE_ASSET` re-queues wherever an asset already has tiles; trashing removes them from wherever they were published and remembers where in the cache, so `EVENT_AFTER_RESTORE_ELEMENT` can make them again. A cache flag stops duplicate jobs and is cleared however the job ends; "ready" for a filesystem is cached for an hour, to avoid a remote check per manifest request. The event handlers log instead of throwing, so a deleted filesystem never blocks asset operations.

**Viewer options.** `Story::getViewerOptions()` returns `infoPosition`, `regionMarkers` and `regionPadding`. These are StoriiiesViewer config, not IIIF, so they are passed to the viewer by the site's templates (see README) and other viewers ignore them. They need unreleased StoriiiesViewer branches (`region-markers`, then `region-padding`, which also fits regions clear of the text panel); the testbed installs a packed build of `region-padding` from `npm-vendor/`.

## Releasing

Bump `version` in `composer.json`, move the `Unreleased` entries in `CHANGELOG.md` under the new version, commit, `git tag <version>`, push with tags. The package is not on Packagist yet, so installs use the VCS repository shown in the README.
