<?php

namespace cogapp\storiiies\web\assets\field;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;

class FieldAsset extends AssetBundle
{
    public $sourcePath = __DIR__ . '/dist';

    public $depends = [
        CpAsset::class,
    ];

    public $js = [
        'field.js',
    ];

    public $css = [
        'field.css',
    ];
}
