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
| `composer check-cs` / `composer fix-cs` | ECS (Craft CMS 4 set) |
| `composer phpstan` | PHPStan level 8 |
| `composer test` | PHPUnit; one test: `vendor/bin/phpunit --filter testName` |

Lefthook runs Biome, the type check and ECS on commit, through the testbed's DDEV container (`lefthook.yml`), so the testbed must be running. CI (`.github/workflows/ci.yml`) runs ECS, PHPStan, PHPUnit, Biome, the type check and the build.

Testbed demo content: `scripts/seed-storiiies-demo.php` in the testbed (gitignored) creates "Göttingen Marktplatz (IIIF demo)" on an external IIIF image and "Dunluce Castle (tiled asset demo)" on a 6000px asset; run it with `ddev craft exec "return require 'scripts/seed-storiiies-demo.php';"`. Front-end pages: `/places/<slug>` and `/storiiies`.

## Architecture

**Field value.** `models/Story.php` is the field value. It is stored as one JSON column (`StoriiiesField::dbType()`), and `Story::fromArray()` is the only way data comes in: it sanitises everything posted from the editor or read from the DB (unknown enum values fall back to defaults, IDs are cast, malformed annotations are dropped). `toStorage()` is its inverse, and `types.ts` mirrors that shape for the editor. Change all three together, and extend `tests/unit/StoryTest.php`. Annotations hold image and audio **asset IDs**, not URLs; `Story::getMediaAssets()` loads them in one query.

**Editor.** In the CP the editor never uses the tiles: it shows an asset through `StoriiiesField::assetPreview()` (a browser-safe copy capped at 4096px, declared to OpenSeadragon at the asset's real size as a one-level `legacy-image-pyramid`, so coordinates stay in original pixels), fetched for a newly chosen asset from `EditorController::actionAsset`. `StoriiiesField::inputHtml()` renders a hidden input (the real form value, JSON) plus an empty div, and registers `window.StoriiiesField.mount(selector, props)`. The React app (`src/web/assets/field/src`) keeps the hidden input in sync and fires a bubbling `change` event so Craft's draft autosave notices. `Viewer.tsx` is OpenSeadragon with an SVG overlay in image coordinates; drags and key nudges move SVG nodes directly (`geometry.ts` `drawRect`) and only commit to React state on release. Pointer maths goes through `windowToImage`, which measures from the viewer element because the CP page scrolls. Vite builds it as one IIFE (`StoriiiesField`); `dist/` is committed so Composer installs need no build step.

**CP look.** The editor uses Craft's own markup and classes (element chips `chip small element`, `btn dashed add icon`, `field`/`heading`/`instructions`, `lightswitch`, `radio-group`) and CP CSS variables, so it follows Craft's styles and dark mode. Avoid class names Craft already styles: `.sel` turned selected cards dark, hence `is-selected`.

**Public endpoints** (site URL rules in `Storiiies.php`, anonymous controllers):

- `ManifestController` builds the manifest. The URL uses the canonical element's UID (`Story::getManifestUrl()`), so drafts link to the live entry. StoriiiesViewer ignores `Image` bodies, so annotation images go inline as `<img>` in a `text/html` `TextualBody`; audio becomes `Sound` bodies; YouTube becomes a `Video` body on the youtube-nocookie embed URL with the IIIF/iiif-av#27 service profile. Volume URLs can be root-relative, so media URLs go through `absoluteUrl()`.
- **Tiles** are IIIF Image API 3 **level 0**: 512px tiles at halving scale factors plus the whole image at each scale (`iiif/TileGrid.php`, unit tested). `jobs/GenerateTiles` cuts them when an element holding a story is saved (`Storiiies.php` events, queued through `iiif/TileStore::queue`, deduplicated for an hour), decoding the original once and resizing each level from the one before. Output goes to `storage/storiiies/tiles/{assetId}/{version}` (version = asset modified time), written to a temp dir and renamed whole. `IiifController` only reads those files and never touches the DB or resizes, so public requests can't cause image work. The manifest answers 503 with `Retry-After` until the job has run. Grid requests are matched within a pixel because OpenSeadragon 4 and 6 round and format sizes differently.

**Viewer options.** `Story::getViewerOptions()` returns `infoPosition`, `regionMarkers` and `regionPadding`. These are StoriiiesViewer config, not IIIF, so they are passed to the viewer by the site's templates (see README) and other viewers ignore them. They need unreleased StoriiiesViewer branches (`region-markers`, then `region-padding`, which also fits regions clear of the text panel); the testbed installs a packed build of `region-padding` from `npm-vendor/`.

## Releasing

Bump `version` in `composer.json`, move the `Unreleased` entries in `CHANGELOG.md` under the new version, commit, `git tag <version>`, push with tags. The package is not on Packagist yet, so installs use the VCS repository shown in the README.
