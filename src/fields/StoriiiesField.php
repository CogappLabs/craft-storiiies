<?php

namespace cogapp\storiiies\fields;

use cogapp\storiiies\iiif\TileStore;
use cogapp\storiiies\models\Story;
use cogapp\storiiies\web\assets\field\FieldAsset;
use Craft;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\elements\Asset;
use craft\gql\GqlEntityRegistry;
use craft\helpers\Cp;
use craft\helpers\Html;
use craft\helpers\Json;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\Type;
use Throwable;
use yii\db\Schema;

class StoriiiesField extends Field
{
    /** Formats browsers display, so the editor can show the file without converting it. */
    private const WEB_FORMATS = ['jpg', 'jpeg', 'png', 'webp', 'gif', 'avif'];
    private const PREVIEW_MAX = 4096;

    /**
     * UIDs of the volumes the image and media can come from and be uploaded to, or "*" for any volume with public URLs.
     *
     * @var string|string[]
     */
    public string|array $volumes = '*';

    /**
     * Handle of the filesystem tiles are published to, or empty for this server's storage folder.
     */
    public string $tilesFs = '';

    public static function displayName(): string
    {
        return 'Storiiies';
    }

    public static function icon(): string
    {
        return 'map-location-dot';
    }

    public static function dbType(): string
    {
        return Schema::TYPE_JSON;
    }

    public static function phpType(): string
    {
        return Story::class;
    }

    public function useFieldset(): bool
    {
        return true;
    }

    public function getSettingsHtml(): ?string
    {
        $options = [];
        foreach (Craft::$app->getVolumes()->getAllVolumes() as $volume) {
            if ($volume->getFs()->hasUrls) {
                $options[] = ['label' => $volume->name, 'value' => $volume->uid];
            }
        }
        return Cp::checkboxSelectFieldHtml([
            'label' => Craft::t('storiiies', 'Volumes'),
            'instructions' => Craft::t('storiiies', 'Where the image and annotation media can be chosen from and uploaded to. Only volumes with public URLs are listed, because the image is published.'),
            'id' => 'volumes',
            'name' => 'volumes',
            'options' => $options,
            'values' => $this->volumes,
            'showAllOption' => true,
        ]) . Cp::selectFieldHtml([
            'label' => Craft::t('storiiies', 'Tile filesystem'),
            'instructions' => Craft::t('storiiies', 'Where image tiles are published. Use a filesystem with public URLs, such as S3, when the site runs on more than one server or its disk is replaced on deploy. Its bucket must allow cross-origin GET requests.'),
            'id' => 'tilesFs',
            'name' => 'tilesFs',
            'options' => [
                ['label' => Craft::t('storiiies', 'This server’s storage folder'), 'value' => ''],
                ...array_values(array_map(
                    fn($fs) => ['label' => $fs->name, 'value' => $fs->handle],
                    array_filter(Craft::$app->getFs()->getAllFilesystems(), fn($fs) => $fs->hasUrls),
                )),
            ],
            'value' => $this->tilesFs,
        ]);
    }

    /**
     * @return array<int, mixed>
     */
    protected function defineRules(): array
    {
        $rules = parent::defineRules();
        $rules[] = [['tilesFs'], function(string $attribute) {
            if ($this->tilesFs === '') {
                return;
            }
            $fs = Craft::$app->getFs()->getFilesystemByHandle($this->tilesFs);
            if ($fs === null || !$fs->hasUrls) {
                $this->addError($attribute, Craft::t('storiiies', 'Choose a filesystem with public URLs.'));
            }
        }];
        return $rules;
    }

    public function normalizeValue(mixed $value, ?ElementInterface $element): Story
    {
        if ($value instanceof Story) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $value = Json::decodeIfJson($value);
        }
        return Story::fromArray(is_array($value) ? $value : [], $element, $this->handle, $this->tilesFs);
    }

    public function serializeValue(mixed $value, ?ElementInterface $element): mixed
    {
        return $value instanceof Story && $value->hasImage() ? $value->toStorage() : null;
    }

    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        return !($value instanceof Story) || !$value->hasImage();
    }

    /**
     * @return array<int, mixed>
     */
    public function getElementValidationRules(): array
    {
        $handle = (string)$this->handle;
        return [
            [
                function(ElementInterface $element) use ($handle) {
                    $story = $element->getFieldValue($handle);
                    if (!$story instanceof Story || !$story->hasImage()) {
                        return;
                    }
                    if (!$story->validate()) {
                        $element->addError("field:$handle", implode(' ', $story->getErrorSummary(false)));
                    }
                    $asset = $story->getAsset();
                    if ($asset !== null && !$this->allowsAsset($asset)) {
                        $element->addError("field:$handle", Craft::t('storiiies', 'Choose an image from one of this field’s volumes.'));
                    }
                },
            ],
        ];
    }

    /**
     * @return Type|array<string, mixed>
     */
    public function getContentGqlType(): Type|array
    {
        $type = GqlEntityRegistry::getOrCreate('StoriiiesStory', fn() => new ObjectType([
            'name' => 'StoriiiesStory',
            'fields' => [
                'manifestUrl' => Type::string(),
                'mode' => Type::string(),
                'summary' => Type::string(),
                'annotationCount' => [
                    'type' => Type::int(),
                    'resolve' => fn(Story $story) => count($story->annotations),
                ],
                'viewerOptions' => [
                    'type' => Type::string(),
                    'description' => 'StoriiiesViewer options, as JSON.',
                    'resolve' => fn(Story $story) => Json::encode($story->getViewerOptions()),
                ],
            ],
        ]));

        return [
            'name' => $this->handle,
            'type' => $type,
            'resolve' => function(ElementInterface $source) {
                $story = $source->getFieldValue((string)$this->handle);
                return $story instanceof Story && $story->hasImage() ? $story : null;
            },
        ];
    }

    public function afterElementSave(ElementInterface $element, bool $isNew): void
    {
        parent::afterElementSave($element, $isNew);
        if ($element->propagating || !$element->isFieldDirty((string)$this->handle)) {
            return;
        }
        $story = $element->getFieldValue((string)$this->handle);
        $asset = $story instanceof Story ? $story->getAsset() : null;
        // Drafts skip validation, so publishing checks the image itself: tiles are public.
        $user = Craft::$app->getUser()->getIdentity();
        if ($asset === null || !$this->allowsAsset($asset) || ($user !== null && !Craft::$app->getElements()->canView($asset, $user))) {
            return;
        }
        try {
            TileStore::queue($asset, $this->tilesFs === '' ? null : $this->tilesFs);
        } catch (Throwable $e) {
            Craft::error("Couldn't queue tiles for asset $asset->id: {$e->getMessage()}", __METHOD__);
        }
    }

    /**
     * Whether this field may publish the asset: from a volume with public URLs, and one of the field's volumes.
     */
    public function allowsAsset(Asset $asset): bool
    {
        $volume = $asset->getVolume();
        return $volume->getFs()->hasUrls
            && ($this->volumes === '*' || in_array($volume->uid, (array)$this->volumes, true));
    }

    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        if (!$value instanceof Story) {
            return '';
        }
        return implode(' ', [$value->summary, ...array_column($value->annotations, 'text')]);
    }

    protected function inputHtml(mixed $value, ?ElementInterface $element, bool $inline): string
    {
        return $this->editorHtml($value, false);
    }

    public function getStaticHtml(mixed $value, ElementInterface $element): string
    {
        return $this->editorHtml($value, true);
    }

    /**
     * What the editor needs to show an asset: a URL the browser can display
     * (converted to JPEG and capped in size where needed) and the asset's real
     * pixel size, which annotation coordinates are in.
     *
     * @return array{id: int, title: string, thumbUrl: string|null, url: string|null, width: int, height: int}
     */
    public static function assetPreview(Asset $asset): array
    {
        $width = (int)$asset->getWidth();
        $height = (int)$asset->getHeight();
        $webFormat = in_array(strtolower($asset->getExtension()), self::WEB_FORMATS, true);
        $url = $webFormat && max($width, $height) <= self::PREVIEW_MAX
            ? $asset->getUrl()
            : $asset->getUrl(array_filter([
                'width' => self::PREVIEW_MAX,
                'height' => self::PREVIEW_MAX,
                'mode' => 'fit',
                'format' => $webFormat ? null : 'jpg',
            ]));

        return [
            'id' => (int)$asset->id,
            'title' => (string)$asset->title,
            'thumbUrl' => Craft::$app->getAssets()->getThumbUrl($asset, 120),
            'url' => $url,
            'width' => $width,
            'height' => $height,
        ];
    }

    private function editorHtml(mixed $value, bool $readOnly): string
    {
        $view = Craft::$app->getView();
        $view->registerAssetBundle(FieldAsset::class);
        $view->registerTranslations('storiiies', array_map('strval', array_keys(require dirname(__DIR__) . '/translations/en/storiiies.php')));

        $id = $this->getInputId();
        $namespacedId = $view->namespaceInputId($id);
        $story = $value instanceof Story ? $value : Story::fromArray([]);
        $asset = $story->getAsset();

        $props = [
            'inputId' => "$namespacedId-value",
            'readOnly' => $readOnly,
            'sources' => $this->volumes === '*'
                ? null
                : array_map(fn(string $uid) => "volume:$uid", (array)$this->volumes),
            'value' => $story->toStorage(),
            'manifestUrl' => $story->getManifestUrl(),
            'asset' => $asset ? self::assetPreview($asset) : null,
            // Cast so an empty map encodes as {}, not [].
            'mediaAssets' => (object)array_map(fn(Asset $media) => [
                'id' => $media->id,
                'title' => $media->title,
                'kind' => $media->kind,
                'thumbUrl' => $media->kind === Asset::KIND_IMAGE ? Craft::$app->getAssets()->getThumbUrl($media, 120) : null,
            ], $story->getMediaAssets()),
        ];

        $view->registerJs('window.StoriiiesField.mount(' . Json::encode("#$namespacedId") . ', ' . Json::encode($props) . ');');

        $hiddenInput = $readOnly ? '' : Html::hiddenInput((string)$this->handle, Json::encode($story->toStorage()), ['id' => "$id-value"]);
        return $hiddenInput . Html::tag('div', '', ['id' => $id, 'class' => 'storiiies-field']);
    }
}
