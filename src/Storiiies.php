<?php

namespace cogapp\storiiies;

use cogapp\storiiies\fields\StoriiiesField;
use cogapp\storiiies\iiif\TileStore;
use Craft;
use craft\base\Plugin;
use craft\elements\Asset;
use craft\events\ElementEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\ReplaceAssetEvent;
use craft\services\Assets;
use craft\services\Elements;
use craft\services\Fields;
use craft\web\UrlManager;
use Throwable;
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
            Assets::class,
            Assets::EVENT_AFTER_REPLACE_ASSET,
            function(ReplaceAssetEvent $event) {
                // Re-cut only where tiles are published and a field still publishes there.
                $targets = TileStore::targets();
                foreach (TileStore::publishedTargets((int)$event->asset->id) as $fsHandle) {
                    if (in_array($fsHandle, $targets, true)) {
                        self::safely(fn() => TileStore::queue($event->asset, $fsHandle));
                    }
                }
            }
        );

        Event::on(
            Elements::class,
            Elements::EVENT_AFTER_DELETE_ELEMENT,
            function(ElementEvent $event) {
                if ($event->element instanceof Asset) {
                    // Trashed images stop being served, but restoring one brings its tiles back.
                    self::safely(fn() => TileStore::remove($event->element, !$event->element->hardDelete));
                }
            }
        );

        Event::on(
            Elements::class,
            Elements::EVENT_AFTER_RESTORE_ELEMENT,
            function(ElementEvent $event) {
                if ($event->element instanceof Asset) {
                    foreach (TileStore::takeTrashedTargets((int)$event->element->id) as $fsHandle) {
                        self::safely(fn() => TileStore::queue($event->element, $fsHandle));
                    }
                }
            }
        );
    }

    /**
     * Tile housekeeping must never stop an asset being saved, replaced or deleted,
     * e.g. when a field names a filesystem that has since been deleted.
     */
    private static function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            Craft::error("Storiiies tiles: {$e->getMessage()}", __METHOD__);
        }
    }
}
