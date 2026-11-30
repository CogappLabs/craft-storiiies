<?php

namespace cogapp\storiiies\controllers;

use cogapp\storiiies\fields\StoriiiesField;
use cogapp\storiiies\iiif\TileStore;
use cogapp\storiiies\models\Story;
use Craft;
use craft\base\Element;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\elements\Asset;
use craft\elements\Entry;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\base\InvalidConfigException;
use yii\web\ForbiddenHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Publishes a Storiiies field as a IIIF Presentation API 3 manifest.
 */
class ManifestController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    public function actionIndex(string $elementUid, string $fieldHandle, ?int $elementId = null): Response
    {
        $element = $this->findElement($elementUid, $elementId);
        $field = $element->getFieldLayout()?->getFieldByHandle($fieldHandle);
        $story = $field instanceof StoriiiesField ? $element->getFieldValue($fieldHandle) : null;

        try {
            $serviceUrl = $story instanceof Story ? $story->getImageServiceUrl() : null;
            $size = $story instanceof Story ? $story->getImageSize() : null;
            if (!$story instanceof Story || $serviceUrl === null || $size === null) {
                throw new NotFoundHttpException('Story not found');
            }
            $this->requireTiles($story, $field);
        } catch (InvalidConfigException $e) {
            // E.g. the field names a tile filesystem that has been deleted.
            Craft::error("Storiiies manifest for $elementUid/$fieldHandle: {$e->getMessage()}", __METHOD__);
            throw new NotFoundHttpException('The image isn’t available.');
        }
        [$width, $height] = $size;
        $language = $element->getSite()->language;
        $siteId = (int)$element->siteId;

        $id = (string)$story->getManifestUrl();
        $canvasId = UrlHelper::removeParam($id, 'elementId') . '/canvas/1';
        $isV2 = $story->serviceType === 'ImageService2';

        $media = $story->getMediaAssets();
        $annotations = array_map(fn(array $annotation) => [
            'id' => "$canvasId/annotations/{$annotation['id']}",
            'type' => 'Annotation',
            'motivation' => 'commenting',
            'body' => $this->annotationBody($annotation, $media, $language, $siteId),
            'target' => $story->mode === 'pin'
                ? [
                    'type' => 'SpecificResource',
                    // Clover resolves the canvas by type, so a bare id string crashes its annotation panel.
                    'source' => ['id' => $canvasId, 'type' => 'Canvas'],
                    'selector' => ['type' => 'PointSelector', 'x' => $annotation['x'], 'y' => $annotation['y']],
                ]
                : "$canvasId#xywh={$annotation['x']},{$annotation['y']},{$annotation['width']},{$annotation['height']}",
        ], $story->annotationsWithin($width, $height));

        $canvas = [
            'id' => $canvasId,
            'type' => 'Canvas',
            'width' => $width,
            'height' => $height,
            'items' => [[
                'id' => "$canvasId/page",
                'type' => 'AnnotationPage',
                'items' => [[
                    'id' => "$canvasId/page/image",
                    'type' => 'Annotation',
                    'motivation' => 'painting',
                    'body' => [
                        'id' => $serviceUrl . ($isV2 ? '/full/full/0/default.jpg' : '/full/max/0/default.jpg'),
                        'type' => 'Image',
                        'format' => 'image/jpeg',
                        'width' => $width,
                        'height' => $height,
                        // Presentation 3 describes Image API 2 services with the older @id/@type keys.
                        'service' => [$isV2
                            ? ['@id' => $serviceUrl, '@type' => 'ImageService2', 'profile' => $story->serviceProfile ?? 'level1']
                            : ['id' => $serviceUrl, 'type' => 'ImageService3', 'profile' => $story->assetId !== null ? 'level0' : ($story->serviceProfile ?? 'level1')],
                        ],
                    ],
                    'target' => $canvasId,
                ]],
            ]],
        ];
        if ($annotations) {
            $canvas['annotations'] = [[
                'id' => "$canvasId/annotations",
                'type' => 'AnnotationPage',
                'items' => $annotations,
            ]];
        }

        $manifest = [
            '@context' => 'http://iiif.io/api/presentation/3/context.json',
            'id' => $id,
            'type' => 'Manifest',
            'label' => [$language => [(string)$element->title]],
        ];
        if ($story->summary !== '') {
            $manifest['summary'] = [$language => [$story->summary]];
        }
        $manifest['items'] = [$canvas];

        $response = $this->response;
        $response->format = Response::FORMAT_RAW;
        $response->content = Json::encode($manifest);
        $response->getHeaders()
            ->set('Content-Type', 'application/ld+json;profile="http://iiif.io/api/presentation/3/context.json"')
            ->set('Access-Control-Allow-Origin', '*')
            // Live manifests change only when an author saves. Anything loaded by element ID is
            // per user, including Matrix entries that aren't drafts themselves but sit in one.
            ->set('Cache-Control', $elementId !== null ? 'private, no-store' : 'public, max-age=60');
        return $response;
    }

    /**
     * The live element, or, with an element ID, a draft, revision or Matrix
     * entry edited inside its owner's draft, for a user who may view it.
     */
    private function findElement(string $elementUid, ?int $elementId): ElementInterface
    {
        $elements = Craft::$app->getElements();
        $siteId = Craft::$app->getSites()->getCurrentSite()->id;

        if ($elementId === null) {
            /** @var class-string<ElementInterface>|null $elementType */
            $elementType = $elements->getElementTypeByUid($elementUid);
            $element = $elementType ? $elementType::find()->uid($elementUid)->siteId($siteId)->one() : null;
            // A Matrix entry is live only if every owner above it is too.
            if (!$element instanceof ElementInterface || !self::isPublic($element)) {
                throw new NotFoundHttpException('Story not found');
            }
            return $element;
        }

        $element = $elements->getElementById($elementId, null, $siteId, [
            'status' => null,
            'drafts' => null,
            'provisionalDrafts' => null,
            'revisions' => null,
        ]);
        $user = Craft::$app->getUser()->getIdentity();
        if (!$element instanceof ElementInterface || $element->getCanonicalUid() !== $elementUid) {
            throw new NotFoundHttpException('Story not found');
        }
        if ($user === null || !$elements->canView($element, $user)) {
            throw new ForbiddenHttpException('You can’t view this draft.');
        }
        return $element;
    }

    private static function isPublic(ElementInterface $element): bool
    {
        for ($el = $element; $el !== null; $el = $el instanceof NestedElementInterface ? $el->getOwner() : null) {
            if ($el->getIsDraft() || $el->getIsRevision() || !in_array($el->getStatus(), [Element::STATUS_ENABLED, Entry::STATUS_LIVE], true)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Tiles are made by a queue job after the story is saved. Until any
     * version is ready, a viewer is told to retry; while a replaced file's new
     * tiles are cut, the previous version keeps serving.
     */
    private function requireTiles(Story $story, StoriiiesField $field): void
    {
        $asset = $story->getAsset();
        if ($asset === null) {
            return;
        }
        if (!$field->allowsAsset($asset) || !TileStore::canTile($asset)) {
            throw new NotFoundHttpException('Image not available');
        }
        $fsHandle = $story->getTilesFs();
        $version = TileStore::version($asset);
        $serving = TileStore::servingVersion($asset, $fsHandle);
        if ($serving !== $version) {
            TileStore::queue($asset, $fsHandle);
        }
        if ($serving !== null) {
            return;
        }
        if (TileStore::hasFailed((int)$asset->id, $version, $fsHandle)) {
            throw new NotFoundHttpException('The image could not be prepared.');
        }
        $this->response->getHeaders()
            ->set('Retry-After', '10')
            ->set('Cache-Control', 'no-store');
        throw new HttpException(503, 'The image is still being prepared.');
    }

    /**
     * StoriiiesViewer renders only TextualBody, Sound and Video bodies, so
     * images go inline as <img> in the HTML text body.
     *
     * @param array{text: string, imageIds: list<int>, audioIds: list<int>, youtubeId: string|null} $annotation
     * @param array<int, Asset> $media
     * @return array<string, mixed>|list<array<string, mixed>>
     */
    private function annotationBody(array $annotation, array $media, string $language, int $siteId): array
    {
        $html = $annotation['text'] === '' ? '' : '<p>' . nl2br(Html::encode($annotation['text']), false) . '</p>';
        foreach ($annotation['imageIds'] as $id) {
            // Not generated now: an anonymous request mustn't trigger image work.
            $url = isset($media[$id]) ? $media[$id]->getUrl(['width' => 1200]) : null;
            if ($url !== null) {
                $html .= '<p>' . Html::img(TileStore::absoluteUrl($url, $siteId), ['alt' => (string)$media[$id]->alt]) . '</p>';
            }
        }
        $textBody = [
            'type' => 'TextualBody',
            'value' => $html,
            'language' => $language,
            'format' => 'text/html',
        ];

        $bodies = [];
        foreach ($annotation['audioIds'] as $id) {
            $audio = $media[$id] ?? null;
            $url = $audio?->kind === Asset::KIND_AUDIO ? $audio->getUrl() : null;
            if ($url !== null) {
                $bodies[] = ['type' => 'Sound', 'id' => TileStore::absoluteUrl($url, $siteId), 'format' => $audio->getMimeType()];
            }
        }

        if ($annotation['youtubeId'] !== null) {
            $embedUrl = "https://www.youtube-nocookie.com/embed/{$annotation['youtubeId']}";
            // The service profile is the YouTube convention proposed in
            // IIIF/iiif-av#27, so other viewers can tell it's YouTube without
            // parsing the URL.
            $bodies[] = [
                'type' => 'Video',
                'id' => $embedUrl,
                'format' => 'text/html',
                'service' => [[
                    'id' => $embedUrl,
                    'type' => 'Service',
                    'profile' => 'https://developers.google.com/youtube/iframe_api_reference',
                ]],
            ];
        }

        return $bodies ? [$textBody, ...$bodies] : $textBody;
    }
}
