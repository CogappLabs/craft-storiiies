# Storiiies for Craft CMS

A Craft CMS 5 field for authoring [Storiiies](https://github.com/CogappLabs/StoriiiesViewer): annotated stories on a single image, published as a IIIF Presentation API 3 manifest that StoriiiesViewer or any IIIF viewer can play.

Authors pick an image, draw regions or drop pins on it, and write text for each annotation. Annotations can carry images and audio from Craft assets, and a YouTube video. Image assets are published as IIIF tiles, so viewers load only the part of a large image they show.

![The Storiiies field in the Craft control panel: a IIIF image of a market square with four regions drawn on it, one selected with resize handles](docs/screenshots/editor.jpg)

## Requirements

- Craft CMS 5
- PHP 8.3+
- Imagick or GD (Craft's image driver), to cut image assets into tiles
- A running queue: tiles are made by a queue job. Craft runs the queue on web requests by default.

## Installation

```bash
composer require cogapp/craft-storiiies
php craft plugin/install storiiies
```

Until the package is on Packagist, add the repository to your project's `composer.json` first:

```json
"repositories": [
  { "type": "vcs", "url": "https://github.com/CogappLabs/craft-storiiies" }
]
```

## Field settings

![The field settings: a Volumes checklist and a Tile filesystem select](docs/screenshots/settings.png)

- **Volumes**: where the image and annotation media can be chosen from and uploaded to. Only volumes with public URLs are listed, because the image is published. Saving an entry checks the image comes from one of them.
- **Tile filesystem**: where the image's tiles are published. Leave it on **This server's storage folder** for a single server with a persistent disk. Choose a filesystem with public URLs (S3, R2 and so on) when the site runs on several servers or its disk is replaced on deploy; viewers then load tiles straight from it. The bucket must allow cross-origin `GET` requests.

## Authoring

1. Choose an image asset, or paste the `info.json` URL of an image on a IIIF Image API 2 or 3 server.
2. Pick **Regions** or **Pins**. The choice is fixed once the story has annotations.
3. Use **Add region** or **Add pin**. Drag a box, click for a default box, or click to drop a pin. From the keyboard, press Enter to place one in the centre of the view. Move a selected annotation with the arrow keys; shift and the arrow keys resize a region.
4. Write the text, and add images, audio or a YouTube link to the selected annotation.
5. Under **Story settings**, set the summary for the title slide, the text panel's corner and region markers.

![The annotation list: each annotation has its text, and the selected one shows its images, audio and YouTube video as Craft element chips](docs/screenshots/annotations.png)

Revisions show the story read-only. Replacing the image with a smaller one moves annotations back onto it.

## Templates

![StoriiiesViewer playing the story on the front end, zoomed to the fountain with the text panel in the top-right corner](docs/screenshots/viewer.jpg)

The field value is a `cogapp\storiiies\models\Story`:

```twig
{% set story = entry.myStoryField %}
{% if story.manifestUrl %}
  <div
    style="height: 70vh"
    data-storiiies-manifest="{{ story.manifestUrl }}"
    data-storiiies-options="{{ story.viewerOptions|json_encode }}"
  ></div>
{% endif %}
```

```js
import StoriiiesViewer from "@cogapp/storiiies-viewer";
import "@cogapp/storiiies-viewer/dist/storiiies-viewer.css";

for (const el of document.querySelectorAll("[data-storiiies-manifest]")) {
  new StoriiiesViewer({
    container: el,
    manifestUrl: el.dataset.storiiiesManifest,
    ...JSON.parse(el.dataset.storiiiesOptions),
  });
}
```

`viewerOptions` holds `infoPosition`, `regionMarkers` and `regionPadding`. They aren't part of IIIF, so only StoriiiesViewer reads them, and they need its unreleased `region-padding` branch (which also keeps zoomed regions clear of the text panel). `regionPadding` (0.15) leaves a margin around each region when the viewer zooms to it, so the manifest keeps the exact box the author drew.

With several stories on one page, for example in a Matrix field, pass `useUrlHash: false` so the viewers don't compete for the URL's `#annotation-N`.

In Live Preview and on drafts, including Matrix entries edited inside a draft, `manifestUrl` carries the element's ID and only loads for users who can view it. A story inside a disabled or draft owner isn't public.

The field is also available in GraphQL as a `StoriiiesStory` with `manifestUrl`, `mode`, `summary`, `annotationCount` and `viewerOptions` (JSON).

## How images are served

| URL | What it serves |
| --- | --- |
| `/storiiies/manifest/{entryUid}/{fieldHandle}` | The IIIF manifest for the live entry, cached for a minute |
| `/storiiies/iiif/{assetId}-{version}/info.json` | An image asset's tiles, when the field publishes to this server |

When an element with a story is saved, a queue job cuts the image into 512px tiles at halving scale factors. Each file is written under the exact path IIIF clients request, so any static file host can serve them. The version is the asset's modified time, so replacing the file gives the tiles new URLs; the job then removes the old version.

- On this server, tiles live in `storage/storiiies/tiles/{assetId}/{version}` and the plugin's controller reads them. Keep `storage/storiiies` out of version control, as the rest of `storage` usually is.
- On a filesystem, they live under `{assetId}/{version}` with a static `info.json`, and the manifest points viewers at the filesystem's URL.

Requests never resize anything, and only images a field allows and the author can view get tiles. Until the first version is ready, the manifest answers 503 with `Retry-After`; when a file is replaced, the previous version keeps serving until the new one is ready. An image that fails to tile is retried after an hour. Trashing an asset removes its tiles; restoring it makes them again.

The tile filesystem should be used only for tiles. After moving a field to another filesystem, remove the old tiles with:

```bash
php craft storiiies/tiles/clear --target=local          # or --target=<filesystem handle>
```

## Manifest output

- Each annotation's text becomes an HTML `TextualBody` in the site's language, with its images as `<img>` (1200px wide, with the asset's alt text), because StoriiiesViewer doesn't render `Image` bodies.
- Audio assets become `Sound` bodies.
- A YouTube video becomes a `Video` body pointing at the youtube-nocookie embed URL, with the YouTube service profile proposed in IIIF/iiif-av#27.
- Pins are `PointSelector` targets. Regions are `#xywh=` fragments.
- External images keep their own Image API version and profile.

## Development

The editor is React and OpenSeadragon, in `src/web/assets/field/src`, built by Vite into `src/web/assets/field/dist`. The built files are committed so Composer installs work without a build step; CI checks they match the source.

```bash
npm ci
npm run build       # rebuild the editor
npm run lint        # Biome
npm run typecheck
npm test            # Vitest

composer install
composer check-cs   # ECS
composer phpstan    # PHPStan level 8
composer test       # PHPUnit
```

## Licence

MIT, for the code.

## Credits

The screenshots show the Göttingen market square photo from the IIIF Image API reference images, by Glen Robson, IIIF Technical Coordinator, licensed [CC BY-SA 3.0](https://creativecommons.org/licenses/by-sa/3.0/) (credited in the [IIIF Cookbook](https://iiif.io/api/cookbook/recipe/0008-rights/)). The screenshots in `docs/screenshots` are shared under the same licence. The small Callanish Stones thumbnail is a photo from [Unsplash](https://unsplash.com/license).
