<?php

namespace cogapp\storiiies\tests\unit;

use cogapp\storiiies\models\Story;
use PHPUnit\Framework\TestCase;

class StoryTest extends TestCase
{
    public function testDefaultsForEmptyInput(): void
    {
        $story = Story::fromArray([]);

        $this->assertFalse($story->hasImage());
        $this->assertSame('region', $story->mode);
        $this->assertSame('top-left', $story->infoPosition);
        $this->assertSame([], $story->annotations);
    }

    public function testUnknownOptionsFallBackToDefaults(): void
    {
        $story = Story::fromArray(['mode' => 'polygon', 'infoPosition' => 'middle']);

        $this->assertSame('region', $story->mode);
        $this->assertSame('top-left', $story->infoPosition);
    }

    public function testAssetWinsOverUrl(): void
    {
        $story = Story::fromArray(['assetId' => '12', 'infoJsonUrl' => 'https://example.org/iiif/a/info.json']);

        $this->assertSame(12, $story->assetId);
        $this->assertNull($story->infoJsonUrl);
    }

    public function testAnnotationsAreRoundedAndMalformedOnesDropped(): void
    {
        $story = Story::fromArray(['annotations' => [
            ['id' => 'a', 'x' => 10.6, 'y' => '20', 'width' => 30.4, 'height' => 0, 'text' => 'Gate'],
            ['x' => 1, 'y' => 1],
            'not an annotation',
            ['id' => 'b', 'text' => ['not', 'a', 'string']],
        ]]);

        $this->assertSame([
            ['id' => 'a', 'x' => 11, 'y' => 20, 'width' => 30, 'height' => 1, 'text' => 'Gate', 'imageIds' => [], 'audioIds' => [], 'youtubeId' => null],
            ['id' => 'b', 'x' => 0, 'y' => 0, 'width' => 1, 'height' => 1, 'text' => '', 'imageIds' => [], 'audioIds' => [], 'youtubeId' => null],
        ], $story->annotations);
    }

    public function testMediaIdsAreCleaned(): void
    {
        $story = Story::fromArray(['annotations' => [
            ['id' => 'a', 'imageIds' => ['4', 4, 'x', null, 7], 'audioIds' => 'nope', 'youtubeId' => 'https://youtu.be/dQw4w9WgXcQ'],
        ]]);

        $this->assertSame([4, 7], $story->annotations[0]['imageIds']);
        $this->assertSame([], $story->annotations[0]['audioIds']);
        $this->assertNull($story->annotations[0]['youtubeId']);
    }

    public function testAnnotationsAreKeptOnTheImage(): void
    {
        $story = Story::fromArray([
            'infoJsonUrl' => 'https://example.org/iiif/a/info.json',
            'width' => 1000,
            'height' => 500,
            'annotations' => [
                ['id' => 'off', 'x' => 900, 'y' => -20, 'width' => 300, 'height' => 100],
                ['id' => 'huge', 'x' => 0, 'y' => 0, 'width' => 5000, 'height' => 5000],
                ['id' => 'beyond', 'x' => 2700, 'y' => 1700, 'width' => 500, 'height' => 500],
            ],
        ]);

        $this->assertSame(['x' => 700, 'y' => 0, 'width' => 300, 'height' => 100], array_intersect_key($story->annotations[0], array_flip(['x', 'y', 'width', 'height'])));
        $this->assertSame(['x' => 0, 'y' => 0, 'width' => 1000, 'height' => 500], array_intersect_key($story->annotations[1], array_flip(['x', 'y', 'width', 'height'])));
        $this->assertSame(['x' => 500, 'y' => 0, 'width' => 500, 'height' => 500], array_intersect_key($story->annotations[2], array_flip(['x', 'y', 'width', 'height'])));
    }

    public function testPinsHaveNoSize(): void
    {
        $story = Story::fromArray(['mode' => 'pin', 'annotations' => [['id' => 'p', 'x' => 5, 'y' => 6, 'width' => 40, 'height' => 40]]]);

        $this->assertSame(0, $story->annotations[0]['width']);
        $this->assertSame(0, $story->annotations[0]['height']);
    }

    public function testServiceTypeIsOnlyKeptForExternalImages(): void
    {
        $this->assertNull(Story::fromArray(['assetId' => 3, 'serviceType' => 'ImageService2'])->serviceType);
        $this->assertNull(Story::fromArray(['infoJsonUrl' => 'https://x.test/info.json', 'serviceType' => 'Nope'])->serviceType);
    }

    public function testUnsafeAndDuplicateAnnotationIdsAreDropped(): void
    {
        $story = Story::fromArray(['annotations' => [
            ['id' => 'ok-1'],
            ['id' => 'ok-1'],
            ['id' => '"><script>'],
            ['id' => str_repeat('a', 65)],
        ]]);

        $this->assertSame(['ok-1'], array_column($story->annotations, 'id'));
    }

    public function testAnnotationsWithinClampToTheRealImageSize(): void
    {
        // Saved against a 1000x500 image whose file was then replaced with a 400x300 one.
        $story = Story::fromArray([
            'infoJsonUrl' => 'https://example.org/iiif/a/info.json',
            'width' => 1000,
            'height' => 500,
            'annotations' => [['id' => 'a', 'x' => 800, 'y' => 400, 'width' => 100, 'height' => 50]],
        ]);

        $within = $story->annotationsWithin(400, 300);

        $this->assertSame([300, 250, 100, 50], [$within[0]['x'], $within[0]['y'], $within[0]['width'], $within[0]['height']]);
    }

    public function testStorageRoundTrips(): void
    {
        $data = [
            'assetId' => null,
            'infoJsonUrl' => 'https://example.org/iiif/a/info.json',
            'width' => 4000,
            'height' => 3000,
            'serviceType' => 'ImageService2',
            'serviceProfile' => 'http://iiif.io/api/image/2/level2.json',
            'mode' => 'pin',
            'summary' => 'A walk round the keep',
            'infoPosition' => 'bottom-right',
            'regionMarkers' => true,
            'annotations' => [[
                'id' => 'a', 'x' => 1, 'y' => 2, 'width' => 0, 'height' => 0, 'text' => 'Here',
                'imageIds' => [4, 5], 'audioIds' => [6], 'youtubeId' => 'dQw4w9WgXcQ',
            ]],
        ];

        $this->assertSame($data, Story::fromArray($data)->toStorage());
    }
}
