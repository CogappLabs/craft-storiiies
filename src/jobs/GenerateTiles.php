<?php

namespace cogapp\storiiies\jobs;

use cogapp\storiiies\iiif\TileGrid;
use cogapp\storiiies\iiif\TileStore;
use Craft;
use craft\elements\Asset;
use craft\helpers\App;
use craft\helpers\FileHelper;
use craft\image\Raster;
use craft\queue\BaseJob;
use Imagine\Gd\Image as ImagineGdImage;
use Imagine\Imagick\Image as ImagickImage;
use Throwable;
use yii\base\Exception;
use yii\queue\RetryableJobInterface;

/**
 * Cuts an image asset into the IIIF level 0 files TileGrid describes and
 * publishes them to local storage or the field's filesystem.
 */
class GenerateTiles extends BaseJob implements RetryableJobInterface
{
    /** Seconds a run may take before the queue counts it as failed; large TIFFs are slow. */
    public const TTR = 1800;

    private const JPEG_QUALITY = 85;

    public int $assetId;

    /** The filesystem handle to publish to, or null for local storage. */
    public ?string $fsHandle = null;

    public function execute($queue): void
    {
        $asset = Asset::find()->id($this->assetId)->status(null)->one();
        if (!$asset instanceof Asset) {
            return;
        }
        $version = TileStore::version($asset);
        try {
            if (TileStore::canTile($asset) && !TileStore::isReady((int)$asset->id, $version, $this->fsHandle)) {
                $this->generate($asset, $version, $queue);
            }
        } catch (Throwable $e) {
            // Stops viewers' retries from queueing the same failing decode over and over.
            TileStore::markFailed((int)$asset->id, $version, $this->fsHandle);
            throw $e;
        } finally {
            Craft::$app->getCache()?->delete(TileStore::queuedKey((int)$asset->id, $version, $this->fsHandle));
        }
    }

    public function getTtr(): int
    {
        return self::TTR;
    }

    public function canRetry($attempt, $error): bool
    {
        return $attempt < 2;
    }

    protected function defaultDescription(): ?string
    {
        return Craft::t('storiiies', 'Generating IIIF tiles');
    }

    /**
     * @param \craft\queue\QueueInterface|\yii\queue\Queue $queue
     */
    private function generate(Asset $asset, int $version, $queue): void
    {
        App::maxPowerCaptain();
        // Local tiles are built beside their final folder, so publishing is a rename.
        $tmp = $this->fsHandle === null
            ? TileStore::localDir((int)$asset->id, $version) . '.' . uniqid() . '.tmp'
            : Craft::$app->getPath()->getTempPath() . '/storiiies-' . uniqid();
        $source = $asset->getCopyOfFile();

        try {
            if (!Craft::$app->getImages()->checkMemoryForImage($source, true)) {
                throw new Exception("Asset $asset->id is too large to load in the available memory.");
            }
            $raster = Craft::$app->getImages()->loadImage($source);
            if (!$raster instanceof Raster) {
                throw new Exception("Asset $asset->id could not be loaded as a raster image.");
            }
            // The decoded image, not the database's record of it, is what gets cut.
            $grid = new TileGrid($raster->getWidth(), $raster->getHeight());

            $files = $grid->files();
            $scaleFactors = $grid->scaleFactors();
            foreach ($scaleFactors as $i => $scale) {
                $this->setProgress($queue, $i / (count($scaleFactors) + 1));
                // Each level is resized from the one before, so the original is decoded once.
                if ($scale > 1) {
                    $raster->resize(...$grid->levelSize($scale));
                }
                $this->writeLevel($raster, array_filter($files, fn(array $crop) => $crop['scale'] === $scale), $tmp);
            }

            $this->setProgress($queue, count($scaleFactors) / (count($scaleFactors) + 1));
            TileStore::publish($asset, $version, $tmp, $grid, $this->fsHandle);
        } finally {
            FileHelper::unlink($source);
            if (is_dir($tmp)) {
                FileHelper::removeDirectory($tmp);
            }
        }
    }

    /**
     * @param array<string, array{scale: int, x: int, y: int, width: int, height: int}> $files
     */
    private function writeLevel(Raster $raster, array $files, string $dir): void
    {
        $image = $raster->getImagineImage() ?? throw new Exception('Image could not be loaded.');
        foreach ($files as $path => $crop) {
            $file = "$dir/$path/0/default.jpg";
            FileHelper::createDirectory(dirname($file));
            // Both crop from the level in place rather than copying it for every tile.
            if ($image instanceof ImagickImage) {
                $region = $image->getImagick()->getImageRegion($crop['width'], $crop['height'], $crop['x'], $crop['y']);
                $region->setImageFormat('jpeg');
                $region->setImageCompressionQuality(self::JPEG_QUALITY);
                $region->writeImage($file);
                $region->clear();
            } elseif ($image instanceof ImagineGdImage) {
                $gd = $image->getGdResource();
                if (!$gd instanceof \GdImage) {
                    throw new Exception('The GD image could not be read.');
                }
                $region = imagecrop($gd, ['x' => $crop['x'], 'y' => $crop['y'], 'width' => $crop['width'], 'height' => $crop['height']])
                    ?: throw new Exception("Couldn't crop $path.");
                imagejpeg($region, $file, self::JPEG_QUALITY);
            } else {
                throw new Exception('Tiles need the Imagick or GD image driver.');
            }
        }
    }
}
