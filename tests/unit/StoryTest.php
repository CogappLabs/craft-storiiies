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
            ['id' => 'a', 'x' => 11, 'y' => 20, 'width' => 30, 'height' => 0, 'text' => 'Gate', 'imageIds' => [], 'audioIds' => [], 'youtubeId' => null],
            ['id' => 'b', 'x' => 0, 'y' => 0, 'width' => 0, 'height' => 0, 'text' => '', 'imageIds' => [], 'audioIds' => [], 'youtubeId' => null],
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

    public function testStorageRoundTrips(): void
    {
        $data = [
            'assetId' => null,
            'infoJsonUrl' => 'https://example.org/iiif/a/info.json',
            'width' => 4000,
            'height' => 3000,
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
