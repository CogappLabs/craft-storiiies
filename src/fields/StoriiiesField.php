<?php

namespace cogapp\storiiies\fields;

use cogapp\storiiies\models\Story;
use cogapp\storiiies\web\assets\field\FieldAsset;
use Craft;
use craft\base\ElementInterface;
use craft\base\Field;
use craft\elements\Asset;
use craft\helpers\Html;
use craft\helpers\Json;
use craft\helpers\UrlHelper;
use yii\db\Schema;

class StoriiiesField extends Field
{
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

    public function normalizeValue(mixed $value, ?ElementInterface $element): Story
    {
        if ($value instanceof Story) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $value = Json::decodeIfJson($value);
        }
        return Story::fromArray(is_array($value) ? $value : [], $element, $this->handle);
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
                    if ($story instanceof Story && !$story->validate()) {
                        $element->addError("field:$handle", implode(' ', $story->getErrorSummary(false)));
                    }
                },
            ],
        ];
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
        $view = Craft::$app->getView();
        $view->registerAssetBundle(FieldAsset::class);

        $id = $this->getInputId();
        $namespacedId = $view->namespaceInputId($id);
        $story = $value instanceof Story ? $value : Story::fromArray([]);

        $props = [
            'inputId' => "$namespacedId-value",
            'value' => $story->toStorage(),
            'assetInfoJsonUrl' => UrlHelper::siteUrl('storiiies/iiif/__ID__/info.json'),
            'manifestUrl' => $story->getManifestUrl(),
            'asset' => ($asset = $story->getAsset()) ? [
                'id' => $asset->id,
                'title' => $asset->title,
                'thumbUrl' => Craft::$app->getAssets()->getThumbUrl($asset, 120),
            ] : null,
            // An object even when empty, so the editor always gets a map.
            'mediaAssets' => (object)array_map(fn($media) => [
                'id' => $media->id,
                'title' => $media->title,
                'kind' => $media->kind,
                'thumbUrl' => $media->kind === Asset::KIND_IMAGE ? Craft::$app->getAssets()->getThumbUrl($media, 120) : null,
            ], $story->getMediaAssets()),
        ];

        $view->registerJs('window.StoriiiesField.mount(' . Json::encode("#$namespacedId") . ', ' . Json::encode($props) . ');');

        return Html::hiddenInput((string)$this->handle, Json::encode($story->toStorage()), ['id' => "$id-value"])
            . Html::tag('div', '', ['id' => $id, 'class' => 'storiiies-field']);
    }
}
