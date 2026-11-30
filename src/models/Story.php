<?php

namespace cogapp\storiiies\models;

use craft\base\ElementInterface;
use craft\base\Model;
use craft\elements\Asset;
use craft\helpers\UrlHelper;

/**
 * The value of a Storiiies field: one image and the annotations on it.
 *
 * The image is either a Craft asset, served as IIIF level 0 by IiifController,
 * or an external IIIF Image API service.
 */
class Story extends Model
{
    public const MODES = ['region', 'pin'];
    public const INFO_POSITIONS = ['top-left', 'top-right', 'bottom-left', 'bottom-right'];

    /**
     * Margin the viewer leaves around a region it zooms to, as a fraction of
     * the region's size on each side. Authors draw tight boxes, and without
     * it the box edges land on the viewer edges.
     */
    public const REGION_PADDING = 0.15;

    public ?int $assetId = null;
    public ?string $infoJsonUrl = null;

    /** Pixel size of an external image, read from its info.json by the editor. */
    public ?int $width = null;
    public ?int $height = null;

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
    private ?Asset $asset = null;

    /** @var array<int, Asset>|null */
    private ?array $mediaAssets = null;

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, ?ElementInterface $element = null, ?string $fieldHandle = null): self
    {
        $story = new self();
        $story->element = $element;
        $story->fieldHandle = $fieldHandle;

        $story->assetId = is_numeric($data['assetId'] ?? null) ? (int)$data['assetId'] : null;
        $url = $data['infoJsonUrl'] ?? null;
        $story->infoJsonUrl = $story->assetId === null && is_string($url) && $url !== '' ? $url : null;
        $story->width = is_numeric($data['width'] ?? null) ? (int)$data['width'] : null;
        $story->height = is_numeric($data['height'] ?? null) ? (int)$data['height'] : null;
        $story->mode = in_array($data['mode'] ?? null, self::MODES, true) ? $data['mode'] : 'region';
        $story->summary = is_string($data['summary'] ?? null) ? $data['summary'] : '';
        $story->infoPosition = in_array($data['infoPosition'] ?? null, self::INFO_POSITIONS, true) ? $data['infoPosition'] : 'top-left';
        $story->regionMarkers = (bool)($data['regionMarkers'] ?? false);

        $annotations = is_array($data['annotations'] ?? null) ? $data['annotations'] : [];
        foreach ($annotations as $annotation) {
            if (!is_array($annotation) || !is_string($annotation['id'] ?? null)) {
                continue;
            }
            $story->annotations[] = [
                'id' => $annotation['id'],
                'x' => (int)round((float)($annotation['x'] ?? 0)),
                'y' => (int)round((float)($annotation['y'] ?? 0)),
                'width' => (int)round((float)($annotation['width'] ?? 0)),
                'height' => (int)round((float)($annotation['height'] ?? 0)),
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
     * The IIIF Image API service id, without "/info.json".
     */
    public function getImageServiceUrl(): ?string
    {
        if ($this->assetId !== null) {
            return UrlHelper::siteUrl("storiiies/iiif/$this->assetId", null, null, $this->element?->siteId);
        }
        if ($this->infoJsonUrl !== null) {
            return preg_replace('#/?(info\.json)?$#', '', $this->infoJsonUrl);
        }
        return null;
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    public function getImageSize(): ?array
    {
        $asset = $this->getAsset();
        if ($asset !== null) {
            $width = $asset->getWidth();
            $height = $asset->getHeight();
            return $width && $height ? [(int)$width, (int)$height] : null;
        }
        return $this->width && $this->height ? [$this->width, $this->height] : null;
    }

    /**
     * Null until the element is saved, because the URL needs its UID. Drafts
     * and revisions get the canonical entry's URL, which serves the live version.
     */
    public function getManifestUrl(): ?string
    {
        $uid = $this->element?->getCanonicalUid();
        if ($uid === null || $this->fieldHandle === null || !$this->hasImage()) {
            return null;
        }
        return UrlHelper::siteUrl(
            "storiiies/manifest/$uid/$this->fieldHandle",
            null,
            null,
            $this->element->siteId,
        );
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
            [['infoJsonUrl'], 'url', 'validSchemes' => ['https', 'http']],
        ];
    }
}
