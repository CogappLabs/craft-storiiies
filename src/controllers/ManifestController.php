<?php

namespace cogapp\storiiies\controllers;

use cogapp\storiiies\models\Story;
use Craft;
use craft\base\ElementInterface;
use craft\elements\Asset;
use craft\helpers\Html;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Publishes a Storiiies field as a IIIF Presentation API 3 manifest.
 */
class ManifestController extends Controller
{
    protected array|bool|int $allowAnonymous = true;

    public function actionIndex(string $elementUid, string $fieldHandle): Response
    {
        $elements = Craft::$app->getElements();
        $elementType = $elements->getElementTypeByUid($elementUid);
        /** @var class-string<ElementInterface>|null $elementType */
        $element = $elementType
            ? $elementType::find()->uid($elementUid)->siteId(Craft::$app->getSites()->getCurrentSite()->id)->one()
            : null;
        $story = $element?->getFieldValue($fieldHandle);

        $serviceUrl = $story instanceof Story ? $story->getImageServiceUrl() : null;
        $size = $story instanceof Story ? $story->getImageSize() : null;
        if (!$story instanceof Story || $serviceUrl === null || $size === null) {
            throw new NotFoundHttpException('Story not found');
        }
        [$width, $height] = $size;

        $id = (string)$story->getManifestUrl();
        $canvasId = "$id/canvas/1";
        // Level 0 asset services only promise the listed sizes, and full size is one of them.
        $imageUrl = $story->assetId !== null
            ? "$serviceUrl/full/$width,$height/0/default.jpg"
            : "$serviceUrl/full/max/0/default.jpg";

        $media = $story->getMediaAssets();
        $annotations = array_map(fn(array $annotation) => [
            'id' => "$canvasId/annotations/{$annotation['id']}",
            'type' => 'Annotation',
            'motivation' => 'commenting',
            'body' => $this->annotationBody($annotation, $media),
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
                        'id' => $imageUrl,
                        'type' => 'Image',
                        'format' => 'image/jpeg',
                        'width' => $width,
                        'height' => $height,
                        'service' => [[
                            'id' => $serviceUrl,
                            'type' => 'ImageService3',
                            'profile' => $story->assetId !== null ? 'level0' : 'level1',
                        ]],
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
            'label' => ['en' => [(string)$element->title]],
        ];
        if ($story->summary !== '') {
            $manifest['summary'] = ['en' => [$story->summary]];
        }
        $manifest['items'] = [$canvas];

        $response = $this->asJson($manifest);
        $response->getHeaders()
            ->set('Content-Type', 'application/ld+json;profile="http://iiif.io/api/presentation/3/context.json"')
            ->set('Access-Control-Allow-Origin', '*');
        return $response;
    }

    /**
     * StoriiiesViewer renders only TextualBody, Sound and Video bodies, so
     * images go inline as <img> in an HTML text body.
     *
     * @param array{text: string, imageIds: list<int>, audioIds: list<int>, youtubeId: string|null} $annotation
     * @param array<int, Asset> $media
     * @return array<string, mixed>|list<array<string, mixed>>
     */
    private function annotationBody(array $annotation, array $media): array
    {
        $images = array_filter(array_map(fn(int $id) => $media[$id] ?? null, $annotation['imageIds']));
        $textBody = $images
            ? [
                'type' => 'TextualBody',
                'value' => '<p>' . nl2br(Html::encode($annotation['text']), false) . '</p>'
                    . implode('', array_map(fn(Asset $image) => '<p>' . Html::img(
                        $this->absoluteUrl($image->getUrl(['width' => 1200], true)),
                        ['alt' => (string)$image->alt],
                    ) . '</p>', $images)),
                'language' => 'en',
                'format' => 'text/html',
            ]
            : [
                'type' => 'TextualBody',
                'value' => $annotation['text'],
                'language' => 'en',
                'format' => 'text/plain',
            ];

        $bodies = [];
        foreach ($annotation['audioIds'] as $id) {
            $audio = $media[$id] ?? null;
            if ($audio?->kind === Asset::KIND_AUDIO) {
                $bodies[] = ['type' => 'Sound', 'id' => $this->absoluteUrl($audio->getUrl()), 'format' => $audio->getMimeType()];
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
    private function absoluteUrl(?string $url): string
    {
        return $url === null || UrlHelper::isAbsoluteUrl($url) ? (string)$url : UrlHelper::siteUrl($url);
    }
}
