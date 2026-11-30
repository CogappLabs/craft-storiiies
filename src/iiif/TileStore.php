<?php

namespace cogapp\storiiies\iiif;

use cogapp\storiiies\jobs\GenerateTiles;
use Craft;
use craft\elements\Asset;
use craft\helpers\FileHelper;
use craft\helpers\Image;
use craft\helpers\Queue;

/**
 * Where an asset's tiles live: `storage/storiiies/tiles/{assetId}/{version}`,
 * the version being the asset's modified time, so a replaced file gets new
 * URLs. Only GenerateTiles writes here; a version directory appears whole, by
 * rename, once every tile is cut.
 */
final class TileStore
{
    public static function root(): string
    {
        return Craft::$app->getPath()->getStoragePath() . '/storiiies/tiles';
    }

    public static function version(Asset $asset): int
    {
        return $asset->dateModified?->getTimestamp() ?? 0;
    }

    public static function dir(int $assetId, int $version): string
    {
        return self::root() . "/$assetId/$version";
    }

    public static function isReady(int $assetId, int $version): bool
    {
        return is_dir(self::dir($assetId, $version));
    }

    public static function hasAnyVersion(int $assetId): bool
    {
        return is_dir(self::root() . "/$assetId");
    }

    /**
     * Rasters only: Craft calls SVG manipulatable, but it can't be cut into JPEG tiles.
     */
    public static function canTile(Asset $asset): bool
    {
        $extension = strtolower($asset->getExtension());
        return $asset->kind === Asset::KIND_IMAGE
            && $extension !== 'svg'
            && Image::canManipulateAsImage($extension)
            && $asset->getWidth()
            && $asset->getHeight();
    }

    /**
     * Queues tile generation unless the tiles exist or a job was queued in the last hour.
     */
    public static function queue(Asset $asset): void
    {
        $version = self::version($asset);
        $key = "storiiies-tiles-queued-$asset->id-$version";
        $cache = Craft::$app->getCache();
        if (self::isReady((int)$asset->id, $version) || !self::canTile($asset) || $cache?->get($key)) {
            return;
        }
        Queue::push(new GenerateTiles(['assetId' => (int)$asset->id]));
        $cache?->set($key, true, 3600);
    }

    public static function remove(int $assetId): void
    {
        FileHelper::removeDirectory(self::root() . "/$assetId");
    }
}
