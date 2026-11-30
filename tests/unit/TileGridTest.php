<?php

namespace cogapp\storiiies\tests\unit;

use cogapp\storiiies\iiif\TileGrid;
use PHPUnit\Framework\TestCase;

class TileGridTest extends TestCase
{
    public function testScaleFactorsStopWhenTheImageFitsOneTile(): void
    {
        $this->assertSame([1, 2, 4, 8, 16], (new TileGrid(6000, 4000))->scaleFactors());
        $this->assertSame([1], (new TileGrid(512, 300))->scaleFactors());
        $this->assertSame([1, 2], (new TileGrid(513, 10))->scaleFactors());
    }

    public function testLevelSizesRoundUp(): void
    {
        $this->assertSame([1500, 1000], (new TileGrid(6000, 4000))->levelSize(4));
        $this->assertSame([376, 251], (new TileGrid(6001, 4001))->levelSize(16));
    }

    public function testTilesCoverTheLevelWithPartialEdges(): void
    {
        $tiles = (new TileGrid(1100, 600))->tiles(1);

        $this->assertCount(6, $tiles);
        $this->assertSame(['column' => 2, 'row' => 1, 'x' => 1024, 'y' => 512, 'width' => 76, 'height' => 88], end($tiles));
    }

    /**
     * The paths are the ones OpenSeadragon builds in IIIFTileSource::getTileUrl for an Image API 3 service.
     */
    public function testFilesUseThePathsOpenSeadragonRequests(): void
    {
        $files = (new TileGrid(6000, 4000))->files();

        $this->assertSame(['scale' => 1, 'x' => 512, 'y' => 1024, 'width' => 512, 'height' => 512], $files['512,1024,512,512/512,512']);
        $this->assertSame(['scale' => 4, 'x' => 1024, 'y' => 0, 'width' => 476, 'height' => 512], $files['4096,0,1904,2048/476,512']);
        $this->assertSame(['scale' => 1, 'x' => 5632, 'y' => 3584, 'width' => 368, 'height' => 416], $files['5632,3584,368,416/368,416']);
        $this->assertSame(['scale' => 16, 'x' => 0, 'y' => 0, 'width' => 375, 'height' => 250], $files['full/375,250']);
        $this->assertSame(['scale' => 1, 'x' => 0, 'y' => 0, 'width' => 6000, 'height' => 4000], $files['full/max']);
        $this->assertArrayNotHasKey('full/6000,4000', $files);
    }

    /**
     * @return iterable<string, array{0: int, 1: int}>
     */
    public static function awkwardSizes(): iterable
    {
        yield 'just over one tile' => [513, 10];
        yield 'just under two tiles' => [1023, 1025];
        yield 'exactly one tile' => [512, 512];
        yield 'exact multiples' => [1024, 2048];
        yield 'landscape' => [6000, 4000];
        yield 'tall and thin' => [300, 5000];
        yield 'odd everything' => [4031, 3023];
    }

    /**
     * Every URL OpenSeadragon's IIIFTileSource::getTileUrl (4.1 and 6.1) builds
     * for an Image API 3 level 0 service must exist as a file.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('awkwardSizes')]
    public function testEveryPathOpenSeadragonRequestsExists(int $width, int $height): void
    {
        $grid = new TileGrid($width, $height);
        $files = $grid->files();
        foreach (self::openSeadragonPaths($grid) as $path) {
            $this->assertArrayHasKey($path, $files, "{$width}x{$height} needs $path");
        }
    }

    /**
     * A port of the IIIF 3 branch of OpenSeadragon's IIIFTileSource::getTileUrl.
     *
     * @return list<string>
     */
    private static function openSeadragonPaths(TileGrid $grid): array
    {
        $paths = [];
        $tile = TileGrid::TILE;
        foreach ($grid->scaleFactors() as $scaleFactor) {
            $scale = 1 / $scaleFactor;
            $levelWidth = (int)ceil($grid->width * $scale);
            $levelHeight = (int)ceil($grid->height * $scale);
            $iiifTileSize = (int)round($tile / $scale);
            for ($y = 0; $y * $tile < $levelHeight; $y++) {
                for ($x = 0; $x * $tile < $levelWidth; $x++) {
                    if ($levelWidth < $tile && $levelHeight < $tile) {
                        $region = 'full';
                        $size = $levelWidth === $grid->width && $levelHeight === $grid->height ? 'max' : "$levelWidth,$levelHeight";
                    } else {
                        $tileX = $x * $iiifTileSize;
                        $tileY = $y * $iiifTileSize;
                        $tileW = min($iiifTileSize, $grid->width - $tileX);
                        $tileH = min($iiifTileSize, $grid->height - $tileY);
                        $region = $tileX === 0 && $tileY === 0 && $tileW === $grid->width && $tileH === $grid->height
                            ? 'full'
                            : "$tileX,$tileY,$tileW,$tileH";
                        $sizeW = min($tile, $levelWidth - $x * $tile);
                        $sizeH = min($tile, $levelHeight - $y * $tile);
                        $size = $sizeW === $grid->width && $sizeH === $grid->height ? 'max' : "$sizeW,$sizeH";
                    }
                    $paths[] = "$region/$size";
                }
            }
        }
        return $paths;
    }

    public function testFilesForASmallImageAreTheWholeImage(): void
    {
        $this->assertSame(['full/max'], array_keys((new TileGrid(500, 300))->files()));
    }

    public function testATileCoveringTheWholeImageHasRegionFull(): void
    {
        $files = (new TileGrid(1000, 512))->files();

        $this->assertArrayHasKey('full/500,256', $files);
        $this->assertArrayHasKey('0,0,512,512/512,512', $files);
        $this->assertArrayHasKey('512,0,488,512/488,512', $files);
    }

    public function testInfoJsonListsTilesAndSmallerSizes(): void
    {
        $info = (new TileGrid(6000, 4000))->infoJson('https://example.test/iiif/1-2');

        $this->assertSame('level0', $info['profile']);
        $this->assertSame([1, 2, 4, 8, 16], $info['tiles'][0]['scaleFactors']);
        $this->assertSame(['width' => 3000, 'height' => 2000], end($info['sizes']));
    }
}
