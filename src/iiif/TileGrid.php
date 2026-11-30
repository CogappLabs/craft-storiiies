<?php

namespace cogapp\storiiies\iiif;

/**
 * The IIIF Image API level 0 layout of one image: 512px tiles at halving
 * scale factors, and the whole image at each scale.
 */
final class TileGrid
{
    public const TILE = 512;

    public function __construct(
        public readonly int $width,
        public readonly int $height,
    ) {
    }

    /**
     * 1, 2, 4… until the whole image fits in one tile.
     *
     * @return list<int>
     */
    public function scaleFactors(): array
    {
        $factors = [1];
        while ((int)ceil(max($this->width, $this->height) / end($factors)) > self::TILE) {
            $factors[] = end($factors) * 2;
        }
        return $factors;
    }

    /**
     * Rounded up, as OpenSeadragon does when it asks for a level.
     *
     * @return array{0: int, 1: int}
     */
    public function levelSize(int $scale): array
    {
        return [(int)ceil($this->width / $scale), (int)ceil($this->height / $scale)];
    }

    /**
     * Each tile of a level, in that level's pixels.
     *
     * @return list<array{column: int, row: int, x: int, y: int, width: int, height: int}>
     */
    public function tiles(int $scale): array
    {
        [$levelWidth, $levelHeight] = $this->levelSize($scale);
        $tiles = [];
        for ($row = 0; $row * self::TILE < $levelHeight; $row++) {
            for ($column = 0; $column * self::TILE < $levelWidth; $column++) {
                $x = $column * self::TILE;
                $y = $row * self::TILE;
                $tiles[] = [
                    'column' => $column,
                    'row' => $row,
                    'x' => $x,
                    'y' => $y,
                    'width' => min(self::TILE, $levelWidth - $x),
                    'height' => min(self::TILE, $levelHeight - $y),
                ];
            }
        }
        return $tiles;
    }

    /**
     * Every file a level 0 service publishes, keyed by its path under the
     * service URL (without "/0/default.jpg"). Paths are exactly what
     * OpenSeadragon requests from an Image API 3 service, so the files can be
     * served statically: a level that fits in one tile is asked for whole, a
     * tile covering the whole image has region "full", and full size is "max".
     *
     * @return array<string, array{scale: int, x: int, y: int, width: int, height: int}> Crops in the level's pixels
     */
    public function files(): array
    {
        $files = [];
        foreach ($this->scaleFactors() as $scale) {
            [$levelWidth, $levelHeight] = $this->levelSize($scale);
            $whole = ['scale' => $scale, 'x' => 0, 'y' => 0, 'width' => $levelWidth, 'height' => $levelHeight];
            $files['full/' . $this->sizeName($levelWidth, $levelHeight)] = $whole;
            if ($levelWidth < self::TILE && $levelHeight < self::TILE) {
                continue;
            }
            foreach ($this->tiles($scale) as $tile) {
                $x = $tile['x'] * $scale;
                $y = $tile['y'] * $scale;
                $w = min(self::TILE * $scale, $this->width - $x);
                $h = min(self::TILE * $scale, $this->height - $y);
                $region = $x === 0 && $y === 0 && $w === $this->width && $h === $this->height ? 'full' : "$x,$y,$w,$h";
                $files[$region . '/' . $this->sizeName($tile['width'], $tile['height'])] = [
                    'scale' => $scale,
                    'x' => $tile['x'],
                    'y' => $tile['y'],
                    'width' => $tile['width'],
                    'height' => $tile['height'],
                ];
            }
        }
        return $files;
    }

    private function sizeName(int $width, int $height): string
    {
        return $width === $this->width && $height === $this->height ? 'max' : "$width,$height";
    }

    /**
     * @return array<string, mixed>
     */
    public function infoJson(string $id): array
    {
        return [
            '@context' => 'http://iiif.io/api/image/3/context.json',
            'id' => $id,
            'type' => 'ImageService3',
            'protocol' => 'http://iiif.io/api/image',
            'profile' => 'level0',
            'width' => $this->width,
            'height' => $this->height,
            // Full size is only published as "max", so it isn't listed as a size.
            'sizes' => array_map(function(int $scale) {
                [$w, $h] = $this->levelSize($scale);
                return ['width' => $w, 'height' => $h];
            }, array_reverse(array_slice($this->scaleFactors(), 1))),
            'tiles' => [[
                'width' => self::TILE,
                'height' => self::TILE,
                'scaleFactors' => $this->scaleFactors(),
            ]],
        ];
    }
}
