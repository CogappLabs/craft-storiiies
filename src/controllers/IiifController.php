<?php

namespace cogapp\storiiies\controllers;

use Craft;
use craft\elements\Asset;
use craft\helpers\FileHelper;
use craft\helpers\UrlHelper;
use craft\image\Raster;
use craft\web\Controller;
use Imagine\Image\Box;
use Imagine\Image\Point;
use Imagine\Imagick\Image as ImagickImage;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Serves image assets as IIIF Image API 3 level 0: 512px tiles at halving
 * scale factors, plus the whole image at each scale.
 *
 * Nothing is made until it's asked for. The first request at a scale resizes
 * the asset to that scale and cuts all of its tiles in one pass, under a
 * mutex, because a viewer asks for many tiles of a level at once. Everything
 * is cached in runtime storage and keyed by the asset's modified date.
 * Requests off the tile grid get a 404, so a client can't ask for arbitrary
 * crops or sizes.
 */
class IiifController extends Controller
{
    private const TILE = 512;
    private const JPEG_QUALITY = 85;

    protected array|bool|int $allowAnonymous = true;

    public function actionInfo(int $assetId): Response
    {
        $asset = $this->findAsset($assetId);
        [$width, $height] = $this->assetSize($asset);
        $scaleFactors = $this->scaleFactors($width, $height);

        $response = $this->asJson([
            '@context' => 'http://iiif.io/api/image/3/context.json',
            'id' => UrlHelper::siteUrl("storiiies/iiif/$assetId"),
            'type' => 'ImageService3',
            'protocol' => 'http://iiif.io/api/image',
            'profile' => 'level0',
            'width' => $width,
            'height' => $height,
            'sizes' => array_map(function(int $scale) use ($width, $height) {
                [$w, $h] = $this->levelSize($width, $height, $scale);
                return ['width' => $w, 'height' => $h];
            }, array_reverse($scaleFactors)),
            'tiles' => [[
                'width' => self::TILE,
                'height' => self::TILE,
                'scaleFactors' => $scaleFactors,
            ]],
        ]);
        $response->getHeaders()
            ->set('Content-Type', 'application/ld+json;profile="http://iiif.io/api/image/3/context.json"')
            ->set('Access-Control-Allow-Origin', '*');
        return $response;
    }

    public function actionImage(int $assetId, string $region, string $size): Response
    {
        $asset = $this->findAsset($assetId);
        [$width, $height] = $this->assetSize($asset);
        $dir = sprintf(
            '%s/storiiies/%d-%d',
            Craft::$app->getPath()->getRuntimePath(),
            $asset->id,
            $asset->dateModified?->getTimestamp() ?? 0,
        );

        if ($region === 'full') {
            $scale = $this->scaleForFullRegion($width, $height, $size)
                ?? throw new NotFoundHttpException('Size not available');
            $path = $this->levelImage($asset, $dir, $scale);
        } else {
            [$scale, $column, $row] = $this->tileForRegion($width, $height, $region, $size)
                ?? throw new NotFoundHttpException('Not a tile');
            $path = "$dir/$scale/{$column}_$row.jpg";
            if (!is_file($path)) {
                $this->cutTiles($asset, $dir, $scale);
            }
        }

        $response = $this->response->sendFile($path, null, [
            'mimeType' => 'image/jpeg',
            'inline' => true,
        ]);
        $response->getHeaders()
            ->set('Access-Control-Allow-Origin', '*')
            ->set('Cache-Control', 'public, max-age=86400');
        return $response;
    }

    private function findAsset(int $assetId): Asset
    {
        $asset = Asset::find()->id($assetId)->kind(Asset::KIND_IMAGE)->one();
        // Assets in volumes without public URLs stay private.
        if (!$asset instanceof Asset || !$asset->getVolume()->getFs()->hasUrls) {
            throw new NotFoundHttpException('Image not found');
        }
        return $asset;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function assetSize(Asset $asset): array
    {
        $width = (int)$asset->getWidth();
        $height = (int)$asset->getHeight();
        if ($width === 0 || $height === 0) {
            throw new NotFoundHttpException('Image has no dimensions');
        }
        return [$width, $height];
    }

    /**
     * 1, 2, 4… until the whole image fits in one tile.
     *
     * @return list<int>
     */
    private function scaleFactors(int $width, int $height): array
    {
        $factors = [1];
        while ((int)ceil(max($width, $height) / end($factors)) > self::TILE) {
            $factors[] = end($factors) * 2;
        }
        return $factors;
    }

    /**
     * Rounded up, as OpenSeadragon does when it asks for a level.
     *
     * @return array{0: int, 1: int}
     */
    private function levelSize(int $width, int $height, int $scale): array
    {
        return [(int)ceil($width / $scale), (int)ceil($height / $scale)];
    }

    /**
     * Parses "max", "w,h" or "w," (IIIF 2 style, which OpenSeadragon 4 sends to level 0 services).
     *
     * @return array{0: int, 1: int|null}|null Null for "max"
     */
    private function parseSize(string $size): ?array
    {
        if ($size === 'max') {
            return null;
        }
        if (!preg_match('/^(\d+),(\d*)$/', $size, $m)) {
            throw new NotFoundHttpException('Unsupported size');
        }
        return [(int)$m[1], $m[2] === '' ? null : (int)$m[2]];
    }

    /**
     * Matches within a pixel, because clients round level sizes differently.
     *
     * @param array{0: int, 1: int|null}|null $requested
     */
    private function sizeMatches(?array $requested, int $width, int $height): bool
    {
        if ($requested === null) {
            return false;
        }
        [$w, $h] = $requested;
        return abs($w - $width) <= 1 && ($h === null || abs($h - $height) <= 1);
    }

    private function scaleForFullRegion(int $width, int $height, string $size): ?int
    {
        $requested = $this->parseSize($size);
        if ($requested === null) {
            return 1;
        }
        foreach ($this->scaleFactors($width, $height) as $scale) {
            if ($this->sizeMatches($requested, ...$this->levelSize($width, $height, $scale))) {
                return $scale;
            }
        }
        return null;
    }

    /**
     * @return array{0: int, 1: int, 2: int}|null Scale factor, column and row
     */
    private function tileForRegion(int $width, int $height, string $region, string $size): ?array
    {
        if (!preg_match('/^(\d+),(\d+),(\d+),(\d+)$/', $region, $m)) {
            return null;
        }
        [, $x, $y, $w, $h] = array_map('intval', $m);
        $requested = $this->parseSize($size);

        foreach ($this->scaleFactors($width, $height) as $scale) {
            $span = self::TILE * $scale;
            if ($x % $span !== 0 || $y % $span !== 0 || $x >= $width || $y >= $height
                || $w !== min($span, $width - $x) || $h !== min($span, $height - $y)) {
                continue;
            }
            [$levelWidth, $levelHeight] = $this->levelSize($width, $height, $scale);
            $tileWidth = min(self::TILE, $levelWidth - intdiv($x, $scale));
            $tileHeight = min(self::TILE, $levelHeight - intdiv($y, $scale));
            $fullSize = $requested === null && $scale === 1;
            if ($fullSize || $this->sizeMatches($requested, $tileWidth, $tileHeight)) {
                return [$scale, intdiv($x, $span), intdiv($y, $span)];
            }
        }
        return null;
    }

    /**
     * The asset resized to a scale factor, made on first request.
     */
    private function levelImage(Asset $asset, string $dir, int $scale): string
    {
        $path = "$dir/level-$scale.jpg";
        if (is_file($path)) {
            return $path;
        }

        [$assetWidth, $assetHeight] = $this->assetSize($asset);
        [$width, $height] = $this->levelSize($assetWidth, $assetHeight, $scale);
        FileHelper::createDirectory($dir);
        $source = $asset->getCopyOfFile();
        $tmp = "$path." . uniqid() . '.tmp.jpg';
        try {
            Craft::$app->getImages()->loadImage($source)->resize($width, $height)->saveAs($tmp);
            rename($tmp, $path);
        } finally {
            FileHelper::unlink($source);
            FileHelper::unlink($tmp);
        }
        return $path;
    }

    private function cutTiles(Asset $asset, string $dir, int $scale): void
    {
        $mutex = Craft::$app->getMutex();
        $lock = "storiiies-tiles-$asset->id-$scale";
        if (!$mutex->acquire($lock, 120)) {
            throw new HttpException(503, 'Tiles are still being made');
        }

        try {
            $tileDir = "$dir/$scale";
            // Another request may have made them while this one waited for the lock.
            if (is_dir($tileDir)) {
                return;
            }

            $raster = Craft::$app->getImages()->loadImage($this->levelImage($asset, $dir, $scale));
            $level = $raster instanceof Raster ? $raster->getImagineImage() : null;
            if ($level === null) {
                throw new NotFoundHttpException('Image could not be loaded');
            }
            $levelWidth = $level->getSize()->getWidth();
            $levelHeight = $level->getSize()->getHeight();

            $tmpDir = "$tileDir." . uniqid();
            FileHelper::createDirectory($tmpDir);
            for ($row = 0; $row * self::TILE < $levelHeight; $row++) {
                for ($column = 0; $column * self::TILE < $levelWidth; $column++) {
                    $x = $column * self::TILE;
                    $y = $row * self::TILE;
                    $w = min(self::TILE, $levelWidth - $x);
                    $h = min(self::TILE, $levelHeight - $y);
                    $path = "$tmpDir/{$column}_$row.jpg";

                    // getImageRegion avoids cloning the whole level for every tile.
                    if ($level instanceof ImagickImage) {
                        $tile = $level->getImagick()->getImageRegion($w, $h, $x, $y);
                        $tile->setImageFormat('jpeg');
                        $tile->setImageCompressionQuality(self::JPEG_QUALITY);
                        $tile->writeImage($path);
                        $tile->clear();
                    } else {
                        $level->copy()->crop(new Point($x, $y), new Box($w, $h))
                            ->save($path, ['jpeg_quality' => self::JPEG_QUALITY]);
                    }
                }
            }
            // Renamed whole, so a tile directory is never seen half-written.
            rename($tmpDir, $tileDir);
        } finally {
            $mutex->release($lock);
        }
    }
}
