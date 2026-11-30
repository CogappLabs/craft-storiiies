<?php

namespace cogapp\storiiies\iiif;

use cogapp\storiiies\fields\StoriiiesField;
use cogapp\storiiies\jobs\GenerateTiles;
use Craft;
use craft\base\FsInterface;
use craft\elements\Asset;
use craft\helpers\App;
use craft\helpers\FileHelper;
use craft\helpers\Image;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\helpers\UrlHelper;
use yii\base\InvalidConfigException;

/**
 * Where an asset's tiles are published: a Craft filesystem chosen in the
 * field's settings, or this server's `storage/storiiies/tiles` when none is.
 *
 * Either way they sit under `{assetId}/{version}`, the version being the
 * asset's modified time, so a replaced file gets new URLs. A version only
 * appears once every tile is written: by rename on local disk, and by
 * writing info.json last on a filesystem. Only GenerateTiles writes here.
 */
final class TileStore
{
    public static function fs(?string $handle): ?FsInterface
    {
        if ($handle === null || $handle === '') {
            return null;
        }
        $handle = (string)App::parseEnv($handle);
        return Craft::$app->getFs()->getFilesystemByHandle($handle)
            ?? throw new InvalidConfigException("No filesystem with the handle “{$handle}” exists.");
    }

    /**
     * Every target a story field publishes to: each field's filesystem, and local storage.
     *
     * @return list<string|null>
     */
    public static function targets(): array
    {
        $handles = [null];
        foreach (Craft::$app->getFields()->getFieldsByType(StoriiiesField::class) as $field) {
            /** @var StoriiiesField $field */
            if ($field->tilesFs !== '' && !in_array($field->tilesFs, $handles, true)) {
                $handles[] = $field->tilesFs;
            }
        }
        return $handles;
    }

    public static function version(Asset $asset): int
    {
        return $asset->dateModified?->getTimestamp() ?? 0;
    }

    public static function localRoot(): string
    {
        return Craft::$app->getPath()->getStoragePath() . '/storiiies/tiles';
    }

    public static function localDir(int $assetId, int $version): string
    {
        return self::localRoot() . "/$assetId/$version";
    }

    /**
     * The IIIF Image API service id, without "/info.json".
     */
    public static function serviceUrl(Asset $asset, ?string $fsHandle, ?int $siteId = null): string
    {
        $path = $asset->id . '/' . self::version($asset);
        $fs = self::fs($fsHandle);
        if ($fs === null) {
            return UrlHelper::siteUrl('storiiies/iiif/' . str_replace('/', '-', $path), null, null, $siteId);
        }
        $rootUrl = $fs->getRootUrl() ?? throw new InvalidConfigException("The “{$fsHandle}” filesystem has no public URL.");
        $url = rtrim($rootUrl, '/') . "/$path";
        // Viewers build tile URLs from info.json's id, and @web has no host when the queue runs from the console.
        return UrlHelper::isAbsoluteUrl($url) ? $url : UrlHelper::siteUrl($url, null, null, $siteId);
    }

    public static function isReady(int $assetId, int $version, ?string $fsHandle): bool
    {
        $fs = self::fs($fsHandle);
        if ($fs === null) {
            return is_dir(self::localDir($assetId, $version));
        }
        // A remote check per manifest request would be slow, so a yes is remembered.
        $key = self::key('ready', $assetId, $version, $fsHandle);
        if (Craft::$app->getCache()?->get($key)) {
            return true;
        }
        $ready = $fs->fileExists("$assetId/$version/info.json");
        if ($ready) {
            Craft::$app->getCache()?->set($key, true);
        }
        return $ready;
    }

    public static function hasAnyVersion(int $assetId, ?string $fsHandle): bool
    {
        $fs = self::fs($fsHandle);
        return $fs === null ? is_dir(self::localRoot() . "/$assetId") : $fs->directoryExists((string)$assetId);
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
    public static function queue(Asset $asset, ?string $fsHandle): void
    {
        $version = self::version($asset);
        $key = self::queuedKey((int)$asset->id, $version, $fsHandle);
        $cache = Craft::$app->getCache();
        if (!self::canTile($asset) || $cache?->get($key) || self::isReady((int)$asset->id, $version, $fsHandle)) {
            return;
        }
        Queue::push(new GenerateTiles(['assetId' => (int)$asset->id, 'fsHandle' => $fsHandle]));
        // Outlives the job's time limit; the job clears it when it ends either way.
        $cache?->set($key, true, GenerateTiles::TTR * 2);
    }

    public static function queuedKey(int $assetId, int $version, ?string $fsHandle): string
    {
        return self::key('queued', $assetId, $version, $fsHandle);
    }

    /**
     * Moves a finished set of tiles from a local folder into place, then removes older versions.
     */
    public static function publish(Asset $asset, string $tmpDir, TileGrid $grid, ?string $fsHandle): void
    {
        $assetId = (int)$asset->id;
        $version = self::version($asset);
        $fs = self::fs($fsHandle);

        if ($fs === null) {
            FileHelper::writeToFile("$tmpDir/size.json", Json::encode(['width' => $grid->width, 'height' => $grid->height]));
            self::removeOldVersions($assetId, $version, null);
            rename($tmpDir, self::localDir($assetId, $version));
            return;
        }

        foreach (FileHelper::findFiles($tmpDir) as $file) {
            $stream = fopen($file, 'rb') ?: throw new InvalidConfigException("Can't read $file.");
            $fs->writeFileFromStream("$assetId/$version/" . substr($file, strlen($tmpDir) + 1), $stream, []);
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
        $fs->write("$assetId/$version/info.json", Json::encode($grid->infoJson(self::serviceUrl($asset, $fsHandle))), []);
        Craft::$app->getCache()?->set(self::key('ready', $assetId, $version, $fsHandle), true);
        self::removeOldVersions($assetId, $version, $fsHandle);
    }

    /**
     * Deletes an asset's tiles from every target. A trashed asset remembers where
     * it had tiles, so restoring it regenerates them there.
     */
    public static function remove(Asset $asset, bool $trashed = false): void
    {
        $assetId = (int)$asset->id;
        $version = self::version($asset);
        $had = [];
        foreach (self::targets() as $fsHandle) {
            if (!self::hasAnyVersion($assetId, $fsHandle)) {
                continue;
            }
            $had[] = $fsHandle;
            $fs = self::fs($fsHandle);
            if ($fs === null) {
                FileHelper::removeDirectory(self::localRoot() . "/$assetId");
            } else {
                $fs->deleteDirectory((string)$assetId);
            }
            Craft::$app->getCache()?->delete(self::key('ready', $assetId, $version, $fsHandle));
        }
        if ($trashed && $had) {
            Craft::$app->getCache()?->set("storiiies-trashed-$assetId", $had);
        }
    }

    /**
     * The targets a restored asset had tiles in before it was trashed.
     *
     * @return list<string|null>
     */
    public static function takeTrashedTargets(int $assetId): array
    {
        $cache = Craft::$app->getCache();
        $had = $cache?->get("storiiies-trashed-$assetId");
        $cache?->delete("storiiies-trashed-$assetId");
        return is_array($had) ? array_values($had) : [];
    }

    private static function removeOldVersions(int $assetId, int $version, ?string $fsHandle): void
    {
        $fs = self::fs($fsHandle);
        if ($fs === null) {
            // Only finished versions have numeric names; anything else is another run's temp dir.
            foreach (glob(self::localRoot() . "/$assetId/*", GLOB_ONLYDIR) ?: [] as $old) {
                if (ctype_digit(basename($old)) && (int)basename($old) !== $version) {
                    FileHelper::removeDirectory($old);
                }
            }
            return;
        }
        foreach ($fs->getFileList((string)$assetId, false) as $item) {
            $name = basename($item->getUri());
            if ($item->getIsDir() && ctype_digit($name) && (int)$name !== $version) {
                $fs->deleteDirectory($item->getUri());
            }
        }
    }

    private static function key(string $what, int $assetId, int $version, ?string $fsHandle): string
    {
        return "storiiies-tiles-$what-$assetId-$version-" . ($fsHandle ?? 'local');
    }
}
