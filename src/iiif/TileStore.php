<?php

namespace cogapp\storiiies\iiif;

use cogapp\storiiies\fields\StoriiiesField;
use cogapp\storiiies\jobs\GenerateTiles;
use Craft;
use craft\base\FsInterface;
use craft\elements\Asset;
use craft\helpers\FileHelper;
use craft\helpers\Image;
use craft\helpers\Json;
use craft\helpers\Queue;
use craft\helpers\UrlHelper;
use Throwable;
use yii\base\InvalidConfigException;

/**
 * Where an asset's tiles are published: a Craft filesystem chosen in the
 * field's settings, or this server's `storage/storiiies/tiles` when none is.
 *
 * Either way they sit under `{assetId}/{version}`, the version being the
 * asset's modified time, so a replaced file gets new URLs. A version only
 * appears once every tile is written: by rename on local disk, and by
 * writing info.json last on a filesystem.
 */
final class TileStore
{
    /** How long a "this version is on the filesystem" answer is trusted. */
    private const READY_TTL = 3600;

    /** How long a failed image waits before another attempt. */
    private const FAILED_TTL = 3600;

    public static function fs(?string $handle): ?FsInterface
    {
        if ($handle === null || $handle === '') {
            return null;
        }
        return Craft::$app->getFs()->getFilesystemByHandle($handle)
            ?? throw new InvalidConfigException("No filesystem with the handle “{$handle}” exists.");
    }

    /**
     * Every target a story field publishes to: local storage and each field's filesystem that still exists.
     *
     * @return list<string|null>
     */
    public static function targets(): array
    {
        $handles = [null];
        foreach (Craft::$app->getFields()->getFieldsByType(StoriiiesField::class) as $field) {
            /** @var StoriiiesField $field */
            if ($field->tilesFs !== '' && !in_array($field->tilesFs, $handles, true)
                && Craft::$app->getFs()->getFilesystemByHandle($field->tilesFs) !== null) {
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
     * The IIIF Image API service id for a version of the asset's tiles, without "/info.json".
     */
    public static function serviceUrl(int $assetId, int $version, ?string $fsHandle, ?int $siteId = null): string
    {
        $fs = self::fs($fsHandle);
        if ($fs === null) {
            return UrlHelper::siteUrl("storiiies/iiif/$assetId-$version", null, null, $siteId);
        }
        $rootUrl = $fs->getRootUrl() ?? throw new InvalidConfigException("The “{$fsHandle}” filesystem has no public URL.");
        $url = rtrim($rootUrl, '/') . "/$assetId/$version";
        // Viewers build tile URLs from info.json's id, and @web has no host when the queue runs from the console.
        return self::absoluteUrl($url, $siteId);
    }

    /**
     * Makes a root-relative URL absolute against the site's scheme and host, not its base path.
     */
    public static function absoluteUrl(string $url, ?int $siteId = null): string
    {
        if (UrlHelper::isAbsoluteUrl($url)) {
            return $url;
        }
        $base = UrlHelper::siteUrl('', null, null, $siteId);
        return str_starts_with($url, '/') ? UrlHelper::hostInfo($base) . $url : rtrim($base, '/') . "/$url";
    }

    public static function isReady(int $assetId, int $version, ?string $fsHandle): bool
    {
        $fs = self::fs($fsHandle);
        if ($fs === null) {
            return is_dir(self::localDir($assetId, $version));
        }
        $key = self::key('ready', $assetId, $version, $fsHandle);
        if (Craft::$app->getCache()?->get($key)) {
            return true;
        }
        $ready = $fs->fileExists("$assetId/$version/info.json");
        if ($ready) {
            Craft::$app->getCache()?->set($key, true, self::READY_TTL);
        }
        return $ready;
    }

    /**
     * The version of the asset's tiles to serve: the current one once it's ready,
     * otherwise the last one published, if it has the same size, so replacing a
     * file doesn't take live stories offline while the new tiles are cut.
     */
    public static function servingVersion(Asset $asset, ?string $fsHandle): ?int
    {
        $assetId = (int)$asset->id;
        $version = self::version($asset);
        if (self::isReady($assetId, $version, $fsHandle)) {
            return $version;
        }
        $published = self::published($assetId)[self::targetKey($fsHandle)] ?? null;
        if ($published !== null
            && $published['width'] === (int)$asset->getWidth()
            && $published['height'] === (int)$asset->getHeight()
            && self::isReady($assetId, $published['version'], $fsHandle)) {
            return $published['version'];
        }
        return null;
    }

    /**
     * Queues tile generation unless the tiles exist, a job is pending, or the image recently failed.
     */
    public static function queue(Asset $asset, ?string $fsHandle): void
    {
        $assetId = (int)$asset->id;
        $version = self::version($asset);
        $cache = Craft::$app->getCache();
        if (!self::canTile($asset)
            || $cache?->get(self::queuedKey($assetId, $version, $fsHandle))
            || self::hasFailed($assetId, $version, $fsHandle)
            || self::isReady($assetId, $version, $fsHandle)) {
            return;
        }
        Queue::push(new GenerateTiles(['assetId' => $assetId, 'fsHandle' => $fsHandle]));
        // Outlives the job's time limit; the job clears it when it ends either way.
        $cache?->set(self::queuedKey($assetId, $version, $fsHandle), true, GenerateTiles::TTR * 2);
    }

    public static function queuedKey(int $assetId, int $version, ?string $fsHandle): string
    {
        return self::key('queued', $assetId, $version, $fsHandle);
    }

    public static function markFailed(int $assetId, int $version, ?string $fsHandle): void
    {
        Craft::$app->getCache()?->set(self::key('failed', $assetId, $version, $fsHandle), true, self::FAILED_TTL);
    }

    public static function hasFailed(int $assetId, int $version, ?string $fsHandle): bool
    {
        return (bool)Craft::$app->getCache()?->get(self::key('failed', $assetId, $version, $fsHandle));
    }

    /**
     * Moves a finished set of tiles from a local folder into place, then removes older versions.
     */
    public static function publish(Asset $asset, int $version, string $tmpDir, TileGrid $grid, ?string $fsHandle): void
    {
        $assetId = (int)$asset->id;
        $fs = self::fs($fsHandle);

        if ($fs === null) {
            FileHelper::writeToFile("$tmpDir/size.json", Json::encode(['width' => $grid->width, 'height' => $grid->height]));
            rename($tmpDir, self::localDir($assetId, $version));
            self::removeStaleLocal($assetId, $version);
        } else {
            foreach (FileHelper::findFiles($tmpDir) as $file) {
                $stream = fopen($file, 'rb') ?: throw new InvalidConfigException("Can't read $file.");
                $fs->writeFileFromStream("$assetId/$version/" . substr($file, strlen($tmpDir) + 1), $stream, []);
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            $fs->write("$assetId/$version/info.json", Json::encode($grid->infoJson(self::serviceUrl($assetId, $version, $fsHandle))), []);
            Craft::$app->getCache()?->set(self::key('ready', $assetId, $version, $fsHandle), true, self::READY_TTL);
            foreach ($fs->getFileList((string)$assetId, false) as $item) {
                $name = basename($item->getUri());
                if ($item->getIsDir() && ctype_digit($name) && self::isOlder((int)$name, $version)) {
                    $fs->deleteDirectory($item->getUri());
                }
            }
        }

        $published = self::published($assetId);
        $previous = $published[self::targetKey($fsHandle)]['version'] ?? null;
        // A slower job for an older file must not replace the record of a newer one.
        if ($previous === null || !self::isOlder($version, $previous)) {
            $published[self::targetKey($fsHandle)] = ['version' => $version, 'width' => $grid->width, 'height' => $grid->height];
            Craft::$app->getCache()?->set(self::publishedKey($assetId), $published, 0);
        }
    }

    /**
     * Deletes an asset's tiles from everywhere they were published. A trashed
     * asset remembers where, so restoring it regenerates them there.
     */
    public static function remove(Asset $asset, bool $trashed = false): void
    {
        $assetId = (int)$asset->id;
        $published = self::published($assetId);
        // Without a record, check every target, so tiles are never left public by a cleared cache.
        $handles = $published
            ? array_map(fn(string $key) => $key === '' ? null : $key, array_keys($published))
            : self::targets();

        $had = [];
        foreach ($handles as $fsHandle) {
            try {
                $fs = self::fs($fsHandle);
                if ($fs === null) {
                    if (is_dir(self::localRoot() . "/$assetId")) {
                        FileHelper::removeDirectory(self::localRoot() . "/$assetId");
                        $had[] = null;
                    }
                } elseif ($published || $fs->directoryExists((string)$assetId)) {
                    $fs->deleteDirectory((string)$assetId);
                    $had[] = $fsHandle;
                }
            } catch (Throwable $e) {
                Craft::error("Couldn't remove tiles for asset $assetId from “{$fsHandle}”: {$e->getMessage()}", __METHOD__);
            }
        }
        Craft::$app->getCache()?->delete(self::publishedKey($assetId));
        if ($trashed && $had) {
            Craft::$app->getCache()?->set("storiiies-trashed-$assetId", $had, 0);
        }
    }

    /**
     * Where an asset has tiles, so a replaced file can be re-cut there.
     *
     * @return list<string|null>
     */
    public static function publishedTargets(int $assetId): array
    {
        $published = self::published($assetId);
        if ($published) {
            return array_map(fn(string $key) => $key === '' ? null : $key, array_keys($published));
        }
        return is_dir(self::localRoot() . "/$assetId") ? [null] : [];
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

    /**
     * Versions are modified times, so a lower number is an older file.
     */
    public static function isOlder(int $version, int $than): bool
    {
        return $version < $than;
    }

    /**
     * Removes older local versions, and temp folders left by runs that were killed.
     */
    private static function removeStaleLocal(int $assetId, int $version): void
    {
        foreach (glob(self::localRoot() . "/$assetId/*", GLOB_ONLYDIR) ?: [] as $dir) {
            $name = basename($dir);
            $stale = ctype_digit($name)
                ? self::isOlder((int)$name, $version)
                : filemtime($dir) < time() - GenerateTiles::TTR * 2;
            if ($stale) {
                FileHelper::removeDirectory($dir);
            }
        }
    }

    /**
     * What was published where, kept in the cache so serving and clean-up need no remote check.
     * Callers fall back to checking targets when it's missing.
     *
     * @return array<string, array{version: int, width: int, height: int}> Keyed by filesystem handle, '' for local
     */
    private static function published(int $assetId): array
    {
        $published = Craft::$app->getCache()?->get(self::publishedKey($assetId));
        return is_array($published) ? $published : [];
    }

    private static function publishedKey(int $assetId): string
    {
        return "storiiies-tiles-published-$assetId";
    }

    private static function targetKey(?string $fsHandle): string
    {
        return $fsHandle ?? '';
    }

    private static function key(string $what, int $assetId, int $version, ?string $fsHandle): string
    {
        return "storiiies-tiles-$what-$assetId-$version-" . ($fsHandle ?? 'local');
    }
}
