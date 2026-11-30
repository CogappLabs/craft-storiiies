<?php

namespace cogapp\storiiies;

use cogapp\storiiies\fields\StoriiiesField;
use cogapp\storiiies\iiif\TileStore;
use cogapp\storiiies\models\Story;
use craft\base\ElementInterface;
use craft\base\Plugin;
use craft\elements\Asset;
use craft\events\ElementEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\services\Elements;
use craft\services\Fields;
use craft\web\UrlManager;
use yii\base\Event;

class Storiiies extends Plugin
{
    public function init(): void
    {
        parent::init();

        Event::on(
            Fields::class,
            Fields::EVENT_REGISTER_FIELD_TYPES,
            function(RegisterComponentTypesEvent $event) {
                $event->types[] = StoriiiesField::class;
            }
        );

        Event::on(
            UrlManager::class,
            UrlManager::EVENT_REGISTER_SITE_URL_RULES,
            function(RegisterUrlRulesEvent $event) {
                $event->rules['storiiies/manifest/<elementUid:[0-9a-f-]{36}>/<fieldHandle:[A-Za-z0-9_]+>'] = 'storiiies/manifest/index';
                $event->rules['storiiies/iiif/<assetId:\d+>-<version:\d+>/info.json'] = 'storiiies/iiif/info';
                $event->rules['storiiies/iiif/<assetId:\d+>-<version:\d+>/<region:[^/]+>/<size:[^/]+>/0/default.jpg'] = 'storiiies/iiif/image';
            }
        );

        Event::on(
            Elements::class,
            Elements::EVENT_AFTER_SAVE_ELEMENT,
            function(ElementEvent $event) {
                $element = $event->element;
                if ($element instanceof Asset) {
                    // A replaced file needs new tiles only if a story already used the asset.
                    if (TileStore::hasAnyVersion((int)$element->id)) {
                        TileStore::queue($element);
                    }
                    return;
                }
                if ($element->propagating) {
                    return;
                }
                foreach (self::storyAssets($element) as $asset) {
                    TileStore::queue($asset);
                }
            }
        );

        Event::on(
            Elements::class,
            Elements::EVENT_AFTER_DELETE_ELEMENT,
            function(ElementEvent $event) {
                if ($event->element instanceof Asset) {
                    TileStore::remove((int)$event->element->id);
                }
            }
        );
    }

    /**
     * @return list<Asset>
     */
    private static function storyAssets(ElementInterface $element): array
    {
        $assets = [];
        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (!$field instanceof StoriiiesField) {
                continue;
            }
            $story = $element->getFieldValue((string)$field->handle);
            $asset = $story instanceof Story ? $story->getAsset() : null;
            if ($asset !== null) {
                $assets[] = $asset;
            }
        }
        return $assets;
    }
}
