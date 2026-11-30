# Storiiies for Craft CMS

A Craft CMS 5 field for authoring [Storiiies](https://github.com/CogappLabs/StoriiiesViewer): annotated stories on a single image, published as a IIIF Presentation API 3 manifest that StoriiiesViewer or any IIIF viewer can play.

Authors pick an image, drop pins or draw regions on it, and write text for each annotation. Annotations can carry images and audio from Craft assets, and a YouTube video.

![The Storiiies field in the Craft control panel: a IIIF image of a market square with four regions drawn on it, one selected with resize handles](docs/screenshots/editor.jpg)

## Requirements

- Craft CMS 5
- PHP 8.3+
- Imagick or GD (Craft's image driver), for serving asset images over IIIF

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

## Usage

Add a **Storiiies** field to an entry type. In the field:

1. Choose an image asset, or paste the `info.json` URL of an image on a IIIF Image API server.
2. Pick **Regions** or **Pins**. The choice is fixed once the story has annotations.
3. Use **Add region** or **Add pin**, then drag a box or click on the image. Move or resize annotations with the mouse, or select one and use the arrow keys (shift and arrows resize a region).
4. Write the text, and add images, audio or a YouTube link to the selected annotation.
5. Under **Story settings**, set the summary for the title slide, the text panel corner and region markers.

![The annotation list: each annotation has its text, and the selected one shows its images, audio and YouTube video as Craft element chips](docs/screenshots/annotations.png)

The manifest uses the entry title as its label.

### URLs

| URL | What it serves |
| --- | --- |
| `/storiiies/manifest/{entryUid}/{fieldHandle}` | The IIIF manifest for the live entry |
| `/storiiies/iiif/{assetId}-{version}/info.json` | An image asset as a IIIF Image API 3 level 0 service |

Asset images are served as 512px tiles at halving scale factors, so a viewer only downloads the part of a large image it shows. The tiles are cut by a queue job when an element with a story is saved, and stored in `storage/storiiies/tiles/{assetId}/{version}`, where the version is the asset's modified time. Requests only ever read those files: an asset no story uses has no tiles to serve, and nothing is resized on request. Until the job has run, the manifest answers 503 with `Retry-After`. Replacing an asset's file queues new tiles and removes the old version; deleting the asset removes its tiles.

Tiles are written to local disk, so this assumes one web server with persistent storage. On hosts that run several servers or replace the disk on each deploy, tiles would exist on one node or vanish; serving them from a shared filesystem is not supported yet. Keep `storage/storiiies` out of version control, as the rest of `storage` usually is.

### Templates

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

`viewerOptions` holds `infoPosition`, `regionMarkers` and `regionPadding`. They aren't part of IIIF, so only StoriiiesViewer reads them, and only builds that support them. `regionPadding` (0.15) leaves a margin around each region when the viewer zooms to it, so the manifest keeps the exact box the author drew.

### Manifest output

- Text becomes a `TextualBody`. With images it becomes `text/html`, and each image is an `<img>` (1200px wide, with the asset's alt text), because StoriiiesViewer doesn't render `Image` bodies.
- Audio assets become `Sound` bodies.
- A YouTube video becomes a `Video` body pointing at the youtube-nocookie embed URL, with the YouTube service profile proposed in IIIF/iiif-av#27.
- Pins are `PointSelector` targets. Regions are `#xywh=` fragments.

## Development

The editor is React and OpenSeadragon, in `src/web/assets/field/src`, built by Vite into `src/web/assets/field/dist`. The built files are committed so Composer installs work without a build step.

```bash
npm ci
npm run build       # rebuild the editor
npm run lint        # Biome
npm run typecheck

composer install
composer check-cs   # ECS
composer phpstan    # PHPStan level 8
composer test       # PHPUnit
```

## Licence

MIT, for the code.

## Credits

The screenshots show the Göttingen market square photo from the IIIF Image API reference images, by Glen Robson, IIIF Technical Coordinator, licensed [CC BY-SA 3.0](https://creativecommons.org/licenses/by-sa/3.0/) (credited in the [IIIF Cookbook](https://iiif.io/api/cookbook/recipe/0008-rights/)). The screenshots in `docs/screenshots` are shared under the same licence. The small Callanish Stones thumbnail is a photo from [Unsplash](https://unsplash.com/license).
