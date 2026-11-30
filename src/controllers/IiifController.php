<?php

namespace cogapp\storiiies\controllers;

use cogapp\storiiies\iiif\TileGrid;
use cogapp\storiiies\iiif\TileStore;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Serves tiles GenerateTiles has published to local storage. Requests only
 * read files: nothing is resized, and only assets used by a saved story have
 * tiles. Fields that publish to a filesystem are served by that filesystem.
 */
class IiifController extends Controller
{
    // A version is immutable: a replaced file gets a new one.
    private const CACHE_CONTROL = 'public, max-age=31536000, immutable';

    protected array|bool|int $allowAnonymous = true;

    public function actionInfo(int $assetId, int $version): Response
    {
        $sizeFile = TileStore::localDir($assetId, $version) . '/size.json';
        if (!is_file($sizeFile)) {
            throw new NotFoundHttpException('Image not found');
        }
        $size = Json::decode((string)file_get_contents($sizeFile));
        $grid = new TileGrid((int)$size['width'], (int)$size['height']);

        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->content = Json::encode($grid->infoJson(UrlHelper::siteUrl("storiiies/iiif/$assetId-$version")));
        $response->getHeaders()
            ->set('Content-Type', 'application/ld+json;profile="http://iiif.io/api/image/3/context.json"')
            ->set('Access-Control-Allow-Origin', '*')
            ->set('Cache-Control', self::CACHE_CONTROL);
        return $response;
    }

    public function actionImage(int $assetId, int $version, string $region, string $size): Response
    {
        // The patterns also keep the path inside the version's folder.
        if (!preg_match('/^(full|\d+,\d+,\d+,\d+)$/', $region) || !preg_match('/^(max|\d+,\d+)$/', $size)) {
            throw new NotFoundHttpException('Not a tile');
        }
        $path = TileStore::localDir($assetId, $version) . "/$region/$size/0/default.jpg";
        if (!is_file($path)) {
            throw new NotFoundHttpException('Tile not found');
        }

        $response = $this->response->sendFile($path, null, [
            'mimeType' => 'image/jpeg',
            'inline' => true,
        ]);
        $response->getHeaders()
            ->set('Access-Control-Allow-Origin', '*')
            ->set('Cache-Control', self::CACHE_CONTROL);
        return $response;
    }
}
