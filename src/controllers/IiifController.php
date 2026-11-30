<?php

namespace cogapp\storiiies\controllers;

use Craft;
use craft\elements\Asset;
use craft\helpers\FileHelper;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Serves image assets as IIIF Image API 3 level 0, with no tiles.
 *
 * The info.json lists a few whole-image sizes, which OpenSeadragon turns into
 * a zoom pyramid. Each size is resized on first request and cached in runtime
 * storage. Only listed sizes are served, so a client can't ask for arbitrary
 * resizes.
 */
class IiifController extends Controller
{
    private const SMALLEST_EDGE = 256;

    protected array|bool|int $allowAnonymous = true;

    public function actionInfo(int $assetId): Response
    {
        $asset = $this->findAsset($assetId);
        [$width, $height] = $this->assetSize($asset);

        $response = $this->asJson([
            '@context' => 'http://iiif.io/api/image/3/context.json',
            'id' => UrlHelper::siteUrl("storiiies/iiif/$assetId"),
            'type' => 'ImageService3',
            'protocol' => 'http://iiif.io/api/image',
            'profile' => 'level0',
            'width' => $width,
            'height' => $height,
            'sizes' => array_map(
                fn(array $size) => ['width' => $size[0], 'height' => $size[1]],
                $this->sizes($width, $height),
            ),
        ]);
        $response->getHeaders()
            ->set('Content-Type', 'application/ld+json;profile="http://iiif.io/api/image/3/context.json"')
            ->set('Access-Control-Allow-Origin', '*');
        return $response;
    }

    public function actionImage(int $assetId, int $width, string $height = ''): Response
    {
        $asset = $this->findAsset($assetId);
        $size = null;
        foreach ($this->sizes(...$this->assetSize($asset)) as $candidate) {
            if ($candidate[0] === $width && ($height === '' || $candidate[1] === (int)$height)) {
                $size = $candidate;
                break;
            }
        }
        if ($size === null) {
            throw new NotFoundHttpException('Size not available');
        }

        $dir = Craft::$app->getPath()->getRuntimePath() . '/storiiies';
        $path = sprintf('%s/%d-%d-%dx%d.jpg', $dir, $asset->id, $asset->dateModified?->getTimestamp() ?? 0, ...$size);

        if (!is_file($path)) {
            FileHelper::createDirectory($dir);
            $source = $asset->getCopyOfFile();
            $tmp = "$path." . uniqid() . '.tmp.jpg';
            try {
                Craft::$app->getImages()->loadImage($source)->resize($size[0], $size[1])->saveAs($tmp);
                rename($tmp, $path);
            } finally {
                FileHelper::unlink($source);
                FileHelper::unlink($tmp);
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
     * Full size, then halves down to about SMALLEST_EDGE on the long side.
     *
     * @return list<array{0: int, 1: int}>
     */
    private function sizes(int $width, int $height): array
    {
        $sizes = [];
        for ($scale = 1; max($width, $height) / $scale >= self::SMALLEST_EDGE || $scale === 1; $scale *= 2) {
            $sizes[] = [(int)round($width / $scale), (int)round($height / $scale)];
        }
        return array_reverse($sizes);
    }
}
