<?php

namespace cogapp\storiiies\controllers;

use cogapp\storiiies\fields\StoriiiesField;
use cogapp\storiiies\iiif\TileStore;
use Craft;
use craft\elements\Asset;
use craft\web\Controller;
use yii\web\Response;

/**
 * Control panel requests from the field editor.
 */
class EditorController extends Controller
{
    public function actionAsset(): ?Response
    {
        $this->requireCpRequest();
        $this->requirePostRequest();
        $this->requireAcceptsJson();

        $asset = Asset::find()->id((int)$this->request->getRequiredBodyParam('assetId'))->one();
        if (!$asset instanceof Asset || !Craft::$app->getElements()->canView($asset)) {
            return $this->asFailure(Craft::t('storiiies', 'The image asset no longer exists.'));
        }
        if (!TileStore::canTile($asset) || !$asset->getVolume()->getFs()->hasUrls) {
            return $this->asFailure(Craft::t('storiiies', 'Choose a JPEG, PNG, WebP or TIFF image from a volume with public URLs.'));
        }
        return $this->asJson(StoriiiesField::assetPreview($asset));
    }
}
