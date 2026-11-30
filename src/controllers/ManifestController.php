<?php

namespace cogapp\storiiies\controllers;

use cogapp\storiiies\fields\StoriiiesField;
use cogapp\storiiies\iiif\TileStore;
use cogapp\storiiies\models\Story;
use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use craft\web\Controller;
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

    public function actionIndex(string $elementUid, string $fieldHandle, ?int $draftId = null, ?int $revisionId = null): Response
    {
        $element = $this->findElement($elementUid, $draftId, $revisionId);
        $field = $element->getFieldLayout()?->getFieldByHandle($fieldHandle);
        $story = $field instanceof StoriiiesField ? $element->getFieldValue($fieldHandle) : null;

        $serviceUrl = $story instanceof Story ? $story->getImageServiceUrl() : null;
        $size = $story instanceof Story ? $story->getImageSize() : null;
        if (!$story instanceof Story || $serviceUrl === null || $size === null) {
            throw new NotFoundHttpException('Story not found');
        }
        $this->requireTiles($story);
        [$width, $height] = $size;
        $language = $element->getSite()->language;

        $id = (string)$story->getManifestUrl();
        $canvasId = UrlHelper::removeParam($id, 'draftId');
        $canvasId = UrlHelper::removeParam($canvasId, 'revisionId') . '/canvas/1';
        $isV2 = $story->serviceType === 'ImageService2';

        $media = $story->getMediaAssets();
        $annotations = array_map(fn(array $annotation) => [
            'id' => "$canvasId/annotations/{$annotation['id']}",
            'type' => 'Annotation',
            'motivation' => 'commenting',
            'body' => $this->annotationBody($annotation, $media, $language),
            'target' => $story->mode === 'pin'
                ? [
                    'type' => 'SpecificResource',
                    // Clover resolves the canvas by type, so a bare id string crashes its annotation panel.
                    'source' => ['id' => $canvasId, 'type' => 'Canvas'],
                    'selector' => ['type' => 'PointSelector', 'x' => $annotation['x'], 'y' => $annotation['y']],
                ]
                : "$canvasId#xywh={$annotation['x']},{$annotation['y']},{$annotation['width']},{$annotation['height']}",
        ], $story->annotations);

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
            // Live manifests change only when an author saves; drafts are per user.
            ->set('Cache-Control', $element->getIsDraft() || $element->getIsRevision() ? 'private, no-store' : 'public, max-age=60');
        return $response;
    }

    /**
     * The live element, or a draft or revision of it for a user who may view that.
     */
    private function findElement(string $elementUid, ?int $draftId, ?int $revisionId): ElementInterface
    {
        /** @var class-string<ElementInterface>|null $elementType */
        $elementType = Craft::$app->getElements()->getElementTypeByUid($elementUid);
        if ($elementType === null) {
            throw new NotFoundHttpException('Story not found');
        }
        $query = $elementType::find()->siteId(Craft::$app->getSites()->getCurrentSite()->id);

        if ($draftId === null && $revisionId === null) {
            $element = $query->uid($elementUid)->one();
        } else {
            $query = $draftId !== null ? $query->draftId($draftId) : $query->revisionId($revisionId);
            $element = $query->status(null)->one();
            $user = Craft::$app->getUser()->getIdentity();
            if ($element instanceof ElementInterface
                && ($element->getCanonicalUid() !== $elementUid || $user === null || !Craft::$app->getElements()->canView($element, $user))) {
                throw new ForbiddenHttpException('You can’t view this draft.');
            }
        }

        if (!$element instanceof ElementInterface) {
            throw new NotFoundHttpException('Story not found');
        }
        return $element;
    }

    /**
     * Tiles are made by a queue job after the story is saved, so a viewer that
     * gets here first is told to retry rather than shown a broken image.
     */
    private function requireTiles(Story $story): void
    {
        $asset = $story->getAsset();
        if ($asset === null || TileStore::isReady((int)$asset->id, TileStore::version($asset), $story->getTilesFs())) {
            return;
        }
        TileStore::queue($asset, $story->getTilesFs());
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
    private function annotationBody(array $annotation, array $media, string $language): array
    {
        $html = $annotation['text'] === '' ? '' : '<p>' . nl2br(Html::encode($annotation['text']), false) . '</p>';
        foreach ($annotation['imageIds'] as $id) {
            $url = isset($media[$id]) ? $media[$id]->getUrl(['width' => 1200], true) : null;
            if ($url !== null) {
                $html .= '<p>' . Html::img($this->absoluteUrl($url), ['alt' => (string)$media[$id]->alt]) . '</p>';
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
                $bodies[] = ['type' => 'Sound', 'id' => $this->absoluteUrl($url), 'format' => $audio->getMimeType()];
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

    /**
     * Volumes can have root-relative URLs, which an external viewer would resolve against its own host.
     */
    private function absoluteUrl(string $url): string
    {
        return UrlHelper::isAbsoluteUrl($url) ? $url : UrlHelper::siteUrl($url);
    }
}
