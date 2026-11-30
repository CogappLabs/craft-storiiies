<?php

namespace cogapp\storiiies\jobs;

use cogapp\storiiies\iiif\TileGrid;
use cogapp\storiiies\iiif\TileStore;
use Craft;
use craft\elements\Asset;
use craft\helpers\App;
use craft\helpers\FileHelper;
use craft\helpers\Json;
use craft\image\Raster;
use craft\queue\BaseJob;
use Imagine\Image\Box;
use Imagine\Image\Point;
use Imagine\Imagick\Image as ImagickImage;
use yii\base\Exception;
use yii\queue\RetryableJobInterface;

/**
 * Cuts an image asset into the IIIF level 0 tiles TileGrid describes.
 */
class GenerateTiles extends BaseJob implements RetryableJobInterface
{
    /** Seconds a run may take before the queue counts it as failed; large TIFFs are slow. */
    public const TTR = 1800;

    private const JPEG_QUALITY = 85;

    public int $assetId;

    public function execute($queue): void
    {
        $asset = Asset::find()->id($this->assetId)->status(null)->one();
        if (!$asset instanceof Asset) {
            return;
        }
        $version = TileStore::version($asset);
        try {
            if (TileStore::canTile($asset) && !TileStore::isReady((int)$asset->id, $version)) {
                $this->generate($asset, $version, $queue);
            }
        } finally {
            // However the run ends, a later request may queue it again.
            Craft::$app->getCache()?->delete(TileStore::queuedKey((int)$asset->id, $version));
        }
    }

    /**
     * @param \craft\queue\QueueInterface|\yii\queue\Queue $queue
     */
    private function generate(Asset $asset, int $version, $queue): void
    {
        App::maxPowerCaptain();
        $grid = new TileGrid((int)$asset->getWidth(), (int)$asset->getHeight());
        $dir = TileStore::dir((int)$asset->id, $version);
        $tmp = "$dir." . uniqid() . '.tmp';
        $source = $asset->getCopyOfFile();

        try {
            if (!Craft::$app->getImages()->checkMemoryForImage($source, true)) {
                throw new Exception("Asset $asset->id is too large to load in the available memory.");
            }
            $raster = Craft::$app->getImages()->loadImage($source);
            if (!$raster instanceof Raster) {
                throw new Exception("Asset $asset->id could not be loaded as a raster image.");
            }

            $scaleFactors = $grid->scaleFactors();
            foreach ($scaleFactors as $i => $scale) {
                $this->setProgress($queue, $i / count($scaleFactors));
                // Each level is resized from the one before, so the original is decoded once.
                if ($scale > 1) {
                    $raster->resize(...$grid->levelSize($scale));
                }
                FileHelper::createDirectory("$tmp/$scale");
                $raster->saveAs("$tmp/full-$scale.jpg");
                $this->cutTiles($raster, $grid, $scale, "$tmp/$scale");
            }
            FileHelper::writeToFile("$tmp/size.json", Json::encode(['width' => $grid->width, 'height' => $grid->height]));

            // Only finished versions: a numeric name. Temp dirs belong to other runs.
            foreach (glob(dirname($dir) . '/*', GLOB_ONLYDIR) ?: [] as $old) {
                if (ctype_digit(basename($old))) {
                    FileHelper::removeDirectory($old);
                }
            }
            rename($tmp, $dir);
        } finally {
            FileHelper::unlink($source);
            if (is_dir($tmp)) {
                FileHelper::removeDirectory($tmp);
            }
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

    private function cutTiles(Raster $raster, TileGrid $grid, int $scale, string $dir): void
    {
        $image = $raster->getImagineImage() ?? throw new Exception('Image could not be loaded.');
        foreach ($grid->tiles($scale) as $tile) {
            $path = "$dir/{$tile['column']}_{$tile['row']}.jpg";
            // getImageRegion avoids cloning the whole level for every tile.
            if ($image instanceof ImagickImage) {
                $region = $image->getImagick()->getImageRegion($tile['width'], $tile['height'], $tile['x'], $tile['y']);
                $region->setImageFormat('jpeg');
                $region->setImageCompressionQuality(self::JPEG_QUALITY);
                $region->writeImage($path);
                $region->clear();
            } else {
                $image->copy()->crop(new Point($tile['x'], $tile['y']), new Box($tile['width'], $tile['height']))
                    ->save($path, ['jpeg_quality' => self::JPEG_QUALITY]);
            }
        }
    }
}
