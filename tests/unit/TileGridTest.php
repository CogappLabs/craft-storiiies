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

    public function testTileForRegionAcceptsTheGridAndBothSizeForms(): void
    {
        $grid = new TileGrid(6000, 4000);

        $this->assertSame([1, 2, 1], $grid->tileForRegion('1024,512,512,512', '512,512'));
        $this->assertSame([1, 2, 1], $grid->tileForRegion('1024,512,512,512', '512,'));
        $this->assertSame([1, 2, 1], $grid->tileForRegion('1024,512,512,512', 'max'));
        $this->assertSame([4, 2, 0], $grid->tileForRegion('4096,0,1904,2048', '476,512'));
        $this->assertSame([1, 11, 7], $grid->tileForRegion('5632,3584,368,416', '368,416'));
    }

    public function testTileForRegionRejectsOffGridRequests(): void
    {
        $grid = new TileGrid(6000, 4000);

        $this->assertNull($grid->tileForRegion('100,100,512,512', '512,512'));
        $this->assertNull($grid->tileForRegion('1024,512,512,512', '300,300'));
        $this->assertNull($grid->tileForRegion('1024,512,512,512', 'pct:50'));
        $this->assertNull($grid->tileForRegion('6144,0,512,512', '512,512'));
        $this->assertNull($grid->tileForRegion('full', '512,512'));
    }

    public function testScaleForFullRegionMatchesLevelsWithinAPixel(): void
    {
        $grid = new TileGrid(6000, 4000);

        $this->assertSame(1, $grid->scaleForFullRegion('max'));
        $this->assertSame(16, $grid->scaleForFullRegion('375,250'));
        $this->assertSame(16, $grid->scaleForFullRegion('376,'));
        $this->assertNull($grid->scaleForFullRegion('400,300'));
        $this->assertNull($grid->scaleForFullRegion('!400,400'));
    }
}
