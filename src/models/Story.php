<?php

namespace cogapp\storiiies\models;

use cogapp\storiiies\iiif\TileStore;
use Craft;
use craft\base\ElementInterface;
use craft\base\Model;
use craft\base\NestedElementInterface;
use craft\elements\Asset;
use craft\helpers\UrlHelper;

/**
 * The value of a Storiiies field: one image and the annotations on it.
 *
 * The image is either a Craft asset, served as IIIF level 0 tiles by
 * IiifController, or an external IIIF Image API service.
 */
class Story extends Model
{
    public const MODES = ['region', 'pin'];
    public const INFO_POSITIONS = ['top-left', 'top-right', 'bottom-left', 'bottom-right'];
    public const SERVICE_TYPES = ['ImageService2', 'ImageService3'];

    /**
     * Margin the viewer leaves around a region it zooms to, as a fraction of
     * the region's size on each side, because authors draw tight boxes.
     */
    public const REGION_PADDING = 0.15;

    public ?int $assetId = null;
    public ?string $infoJsonUrl = null;

    /** Pixel size of the image, set by the editor once the image has loaded. */
    public ?int $width = null;
    public ?int $height = null;

    /** An external service's Image API version and profile, read from its info.json by the editor. */
    public ?string $serviceType = null;
    public ?string $serviceProfile = null;

    public string $mode = 'region';
    public string $summary = '';
    public string $infoPosition = 'top-left';
    public bool $regionMarkers = false;

    /**
     * Pins have zero width and height. Images and audio are asset IDs.
     *
     * @var list<array{id: string, x: int, y: int, width: int, height: int, text: string, imageIds: list<int>, audioIds: list<int>, youtubeId: string|null}>
     */
    public array $annotations = [];

    private ?ElementInterface $element = null;
    private ?string $fieldHandle = null;
    private ?string $tilesFs = null;
    private ?Asset $asset = null;

    /** @var array<int, Asset>|null */
    private ?array $mediaAssets = null;

    /**
     * @param array<string, mixed> $data
     * @param string|null $tilesFs The field's tile filesystem handle; null or empty for local storage
     */
    public static function fromArray(array $data, ?ElementInterface $element = null, ?string $fieldHandle = null, ?string $tilesFs = null): self
    {
        $story = new self();
        $story->element = $element;
        $story->fieldHandle = $fieldHandle;
        $story->tilesFs = $tilesFs === '' ? null : $tilesFs;

        $story->assetId = is_numeric($data['assetId'] ?? null) ? (int)$data['assetId'] : null;
        $url = $data['infoJsonUrl'] ?? null;
        $story->infoJsonUrl = $story->assetId === null && is_string($url) && $url !== '' ? $url : null;
        $story->width = is_numeric($data['width'] ?? null) && $data['width'] > 0 ? (int)$data['width'] : null;
        $story->height = is_numeric($data['height'] ?? null) && $data['height'] > 0 ? (int)$data['height'] : null;
        if ($story->infoJsonUrl !== null) {
            $story->serviceType = in_array($data['serviceType'] ?? null, self::SERVICE_TYPES, true) ? $data['serviceType'] : null;
            $story->serviceProfile = is_string($data['serviceProfile'] ?? null) ? $data['serviceProfile'] : null;
        }
        $story->mode = in_array($data['mode'] ?? null, self::MODES, true) ? $data['mode'] : 'region';
        $story->summary = is_string($data['summary'] ?? null) ? $data['summary'] : '';
        $story->infoPosition = in_array($data['infoPosition'] ?? null, self::INFO_POSITIONS, true) ? $data['infoPosition'] : 'top-left';
        $story->regionMarkers = (bool)($data['regionMarkers'] ?? false);

        $annotations = is_array($data['annotations'] ?? null) ? $data['annotations'] : [];
        $seen = [];
        foreach ($annotations as $annotation) {
            // IDs go into manifest IRIs, HTML ids and CSS selectors.
            $id = $annotation['id'] ?? null;
            if (!is_array($annotation) || !is_string($id) || !preg_match('/^[\w-]{1,64}$/', $id) || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $story->annotations[] = [
                'id' => $id,
                ...self::clampRect(
                    $story->mode,
                    (int)round((float)($annotation['x'] ?? 0)),
                    (int)round((float)($annotation['y'] ?? 0)),
                    (int)round((float)($annotation['width'] ?? 0)),
                    (int)round((float)($annotation['height'] ?? 0)),
                    $story->width,
                    $story->height,
                ),
                'text' => is_string($annotation['text'] ?? null) ? $annotation['text'] : '',
                'imageIds' => self::ids($annotation['imageIds'] ?? null),
                'audioIds' => self::ids($annotation['audioIds'] ?? null),
                'youtubeId' => is_string($annotation['youtubeId'] ?? null) && preg_match('/^[\w-]{11}$/', $annotation['youtubeId'])
                    ? $annotation['youtubeId']
                    : null,
            ];
        }

        return $story;
    }

    /**
     * Pins have no size and regions at least a pixel; both stay on the image when its size is known.
     *
     * @return array{x: int, y: int, width: int, height: int}
     */
    public static function clampRect(string $mode, int $x, int $y, int $width, int $height, ?int $imageWidth, ?int $imageHeight): array
    {
        if ($mode === 'pin') {
            [$width, $height] = [0, 0];
        } else {
            [$width, $height] = [max(1, $width), max(1, $height)];
        }
        $x = max(0, $x);
        $y = max(0, $y);
        if ($imageWidth !== null && $imageHeight !== null) {
            $width = min($width, $imageWidth);
            $height = min($height, $imageHeight);
            $x = min($x, $imageWidth - $width);
            $y = min($y, $imageHeight - $height);
        }
        return ['x' => max(0, $x), 'y' => max(0, $y), 'width' => $width, 'height' => $height];
    }

    /**
     * The annotations kept on an image of this size, which can differ from the
     * size the editor saved with once an asset's file is replaced.
     *
     * @return list<array{id: string, x: int, y: int, width: int, height: int, text: string, imageIds: list<int>, audioIds: list<int>, youtubeId: string|null}>
     */
    public function annotationsWithin(int $imageWidth, int $imageHeight): array
    {
        return array_map(fn(array $a) => [
            ...$a,
            ...self::clampRect($this->mode, $a['x'], $a['y'], $a['width'], $a['height'], $imageWidth, $imageHeight),
        ], $this->annotations);
    }

    /**
     * @return list<int>
     */
    private static function ids(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_unique(array_map('intval', array_filter($value, 'is_numeric'))));
    }

    /**
     * @return array<string, mixed>
     */
    public function toStorage(): array
    {
        return [
            'assetId' => $this->assetId,
            'infoJsonUrl' => $this->infoJsonUrl,
            'width' => $this->width,
            'height' => $this->height,
            'serviceType' => $this->serviceType,
            'serviceProfile' => $this->serviceProfile,
            'mode' => $this->mode,
            'summary' => $this->summary,
            'infoPosition' => $this->infoPosition,
            'regionMarkers' => $this->regionMarkers,
            'annotations' => $this->annotations,
        ];
    }

    public function hasImage(): bool
    {
        return $this->assetId !== null || $this->infoJsonUrl !== null;
    }

    public function getElement(): ?ElementInterface
    {
        return $this->element;
    }

    public function getTilesFs(): ?string
    {
        return $this->tilesFs;
    }

    public function getAsset(): ?Asset
    {
        if ($this->assetId === null) {
            return null;
        }
        if ($this->asset === null) {
            $asset = Asset::find()->id($this->assetId)->kind(Asset::KIND_IMAGE)->status(null)->one();
            $this->asset = $asset instanceof Asset ? $asset : null;
        }
        return $this->asset;
    }

    /**
     * Every asset the annotations use, keyed by ID. Missing or disabled assets are left out.
     *
     * @return array<int, Asset>
     */
    public function getMediaAssets(): array
    {
        if ($this->mediaAssets === null) {
            $ids = [];
            foreach ($this->annotations as $annotation) {
                array_push($ids, ...$annotation['imageIds'], ...$annotation['audioIds']);
            }
            $this->mediaAssets = [];
            if ($ids) {
                foreach (Asset::find()->id(array_unique($ids))->all() as $asset) {
                    $this->mediaAssets[(int)$asset->id] = $asset;
                }
            }
        }
        return $this->mediaAssets;
    }

    /**
     * The IIIF Image API service id, without "/info.json". An asset's includes its
     * version, so replacing the file changes every tile URL.
     */
    public function getImageServiceUrl(): ?string
    {
        $asset = $this->getAsset();
        if ($asset !== null) {
            $version = TileStore::servingVersion($asset, $this->tilesFs) ?? TileStore::version($asset);
            return TileStore::serviceUrl((int)$asset->id, $version, $this->tilesFs, $this->element?->siteId);
        }
        if ($this->infoJsonUrl !== null) {
            return preg_replace('#/?(info\.json)?$#', '', $this->infoJsonUrl);
        }
        return null;
    }

    /**
     * Null when the image is a deleted asset or an external image whose size the editor hasn't read.
     *
     * @return array{0: int, 1: int}|null
     */
    public function getImageSize(): ?array
    {
        if ($this->assetId !== null) {
            $asset = $this->getAsset();
            $width = $asset?->getWidth();
            $height = $asset?->getHeight();
            return $width && $height ? [(int)$width, (int)$height] : null;
        }
        return $this->width && $this->height ? [$this->width, $this->height] : null;
    }

    /**
     * Null until the element is saved, because the URL needs its UID. Anything
     * other than the live element (a draft, a revision, or a Matrix entry
     * edited inside its owner's draft) adds its own ID, which only users who
     * can view it can load.
     */
    public function getManifestUrl(): ?string
    {
        $uid = $this->element?->getCanonicalUid();
        if ($uid === null || $this->fieldHandle === null || !$this->hasImage()) {
            return null;
        }
        $params = self::isCanonicalChain($this->element) ? null : ['elementId' => $this->element->id];
        return UrlHelper::siteUrl(
            "storiiies/manifest/$uid/$this->fieldHandle",
            $params,
            null,
            $this->element->siteId,
        );
    }

    /**
     * Whether the element and every owner above it are canonical: no drafts, revisions or derivatives.
     */
    public static function isCanonicalChain(ElementInterface $element): bool
    {
        for ($el = $element; $el !== null; $el = $el instanceof NestedElementInterface ? $el->getOwner() : null) {
            if ($el->getIsDraft() || $el->getIsRevision() || $el->getIsDerivative()) {
                return false;
            }
        }
        return true;
    }

    /**
     * StoriiiesViewer options that aren't part of the IIIF manifest.
     *
     * @return array{infoPosition: string, regionMarkers: bool, regionPadding: float}
     */
    public function getViewerOptions(): array
    {
        return [
            'infoPosition' => $this->infoPosition,
            'regionMarkers' => $this->regionMarkers,
            'regionPadding' => self::REGION_PADDING,
        ];
    }

    /**
     * @return array<int, mixed>
     */
    protected function defineRules(): array
    {
        return [
            [
                ['infoJsonUrl'],
                'url',
                'validSchemes' => ['http', 'https'],
                // Yii's default needs a dot in the host, which rejects localhost IIIF servers in development.
                'pattern' => '/^{schemes}:\/\/([A-Z0-9][A-Z0-9_-]*)(\.[A-Z0-9][A-Z0-9_-]*)*(?::\d{1,5})?(?:$|[?\/#])/i',
                'message' => Craft::t('storiiies', 'The IIIF image URL must be an http or https URL.'),
            ],
            [['assetId'], function(string $attribute) {
                $asset = $this->getAsset();
                if ($asset === null) {
                    $this->addError($attribute, Craft::t('storiiies', 'The image asset no longer exists.'));
                } elseif (!TileStore::canTile($asset) || !$asset->getVolume()->getFs()->hasUrls) {
                    $this->addError($attribute, Craft::t('storiiies', 'Choose a raster image (not SVG) from a volume with public URLs.'));
                }
            }],
        ];
    }
}
