<?php

namespace cogapp\storiiies\console\controllers;

use cogapp\storiiies\iiif\TileStore;
use Craft;
use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\FileHelper;
use yii\console\ExitCode;

/**
 * Manages published IIIF tiles.
 */
class TilesController extends Controller
{
    /**
     * @var string The target to clear: "local", or a filesystem handle.
     */
    public string $target = '';

    public function options($actionID): array
    {
        return [...parent::options($actionID), 'target'];
    }

    /**
     * Removes every story tile from a target, e.g. after a field moves to
     * another filesystem. Stories still publishing there regenerate on their
     * next view. The filesystem should be dedicated to tiles: this deletes its
     * numbered top-level folders.
     */
    public function actionClear(): int
    {
        if ($this->target === '') {
            $this->stderr("Pass --target=local or --target=<filesystem handle>.\n", Console::FG_RED);
            return ExitCode::USAGE;
        }
        $fsHandle = $this->target === 'local' ? null : $this->target;
        if (in_array($fsHandle, TileStore::targets(), true)
            && !$this->confirm("A Storiiies field still publishes to “{$this->target}”. Clear it anyway?")) {
            return ExitCode::OK;
        }

        $fs = TileStore::fs($fsHandle);
        $cleared = 0;
        if ($fs === null) {
            foreach (glob(TileStore::localRoot() . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                if (ctype_digit(basename($dir))) {
                    FileHelper::removeDirectory($dir);
                    $cleared++;
                }
            }
        } else {
            foreach ($fs->getFileList('', false) as $item) {
                if ($item->getIsDir() && ctype_digit(basename($item->getUri()))) {
                    $fs->deleteDirectory($item->getUri());
                    $cleared++;
                }
            }
        }
        // Records and ready flags for the cleared target would now be wrong.
        Craft::$app->getCache()?->flush();
        $this->stdout("Cleared tiles for $cleared assets from {$this->target}.\n", Console::FG_GREEN);
        return ExitCode::OK;
    }
}
