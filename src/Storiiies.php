<?php

namespace cogapp\storiiies;

use cogapp\storiiies\fields\StoriiiesField;
use craft\base\Plugin;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterUrlRulesEvent;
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
                $event->rules['storiiies/iiif/<assetId:\d+>/info.json'] = 'storiiies/iiif/info';
                $event->rules['storiiies/iiif/<assetId:\d+>/full/<width:\d+>,<height:\d*>/0/default.jpg'] = 'storiiies/iiif/image';
            }
        );
    }
}
