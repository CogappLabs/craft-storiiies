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

/**
 * Cuts an image asset into the IIIF level 0 tiles TileGrid describes.
 */
class GenerateTiles extends BaseJob
{
    private const JPEG_QUALITY = 85;

    public int $assetId;

    public function execute($queue): void
    {
        $asset = Asset::find()->id($this->assetId)->status(null)->one();
        if (!$asset instanceof Asset || !TileStore::canTile($asset)) {
            return;
        }
        $version = TileStore::version($asset);
        if (TileStore::isReady((int)$asset->id, $version)) {
            return;
        }

        App::maxPowerCaptain();
        $grid = new TileGrid((int)$asset->getWidth(), (int)$asset->getHeight());
        $dir = TileStore::dir((int)$asset->id, $version);
        $tmp = "$dir." . uniqid() . '.tmp';
        $source = $asset->getCopyOfFile();

        try {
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

            foreach (glob(dirname($dir) . '/*', GLOB_ONLYDIR) ?: [] as $old) {
                if ($old !== $tmp) {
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
