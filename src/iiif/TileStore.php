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
     * Queues tile generation unless the tiles exist or a job for them is pending.
     */
    public static function queue(Asset $asset): void
    {
        $version = self::version($asset);
        $key = self::queuedKey((int)$asset->id, $version);
        $cache = Craft::$app->getCache();
        if (self::isReady((int)$asset->id, $version) || !self::canTile($asset) || $cache?->get($key)) {
            return;
        }
        Queue::push(new GenerateTiles(['assetId' => (int)$asset->id]));
        // Outlives the job's time limit; the job clears it when it ends either way.
        $cache?->set($key, true, GenerateTiles::TTR * 2);
    }

    public static function queuedKey(int $assetId, int $version): string
    {
        return "storiiies-tiles-queued-$assetId-$version";
    }

    /**
     * Deletes an asset's tiles. A trashed asset keeps a marker, so restoring it regenerates them.
     */
    public static function remove(int $assetId, bool $trashed = false): void
    {
        $dir = self::root() . "/$assetId";
        FileHelper::removeDirectory($dir);
        if ($trashed) {
            FileHelper::writeToFile("$dir/.trashed", '');
        }
    }

    public static function wasTrashed(int $assetId): bool
    {
        $marker = self::root() . "/$assetId/.trashed";
        if (!is_file($marker)) {
            return false;
        }
        FileHelper::unlink($marker);
        return true;
    }
}
