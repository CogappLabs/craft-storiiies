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
     * The scale factor a `full` region request asks for, or null if it isn't one of ours.
     */
    public function scaleForFullRegion(string $size): ?int
    {
        $requested = self::parseSize($size);
        if ($requested === false) {
            return null;
        }
        if ($requested === null) {
            return 1;
        }
        foreach ($this->scaleFactors() as $scale) {
            if (self::sizeMatches($requested, ...$this->levelSize($scale))) {
                return $scale;
            }
        }
        return null;
    }

    /**
     * Only regions on the tile grid are tiles, so a client can't ask for arbitrary crops.
     *
     * @return array{0: int, 1: int, 2: int}|null Scale factor, column and row
     */
    public function tileForRegion(string $region, string $size): ?array
    {
        if (!preg_match('/^(\d+),(\d+),(\d+),(\d+)$/', $region, $m)) {
            return null;
        }
        [, $x, $y, $w, $h] = array_map('intval', $m);
        $requested = self::parseSize($size);
        if ($requested === false) {
            return null;
        }

        foreach ($this->scaleFactors() as $scale) {
            $span = self::TILE * $scale;
            if ($x % $span !== 0 || $y % $span !== 0 || $x >= $this->width || $y >= $this->height
                || $w !== min($span, $this->width - $x) || $h !== min($span, $this->height - $y)) {
                continue;
            }
            [$levelWidth, $levelHeight] = $this->levelSize($scale);
            $tileWidth = min(self::TILE, $levelWidth - intdiv($x, $scale));
            $tileHeight = min(self::TILE, $levelHeight - intdiv($y, $scale));
            $fullSize = $requested === null && $scale === 1;
            if ($fullSize || ($requested !== null && self::sizeMatches($requested, $tileWidth, $tileHeight))) {
                return [$scale, intdiv($x, $span), intdiv($y, $span)];
            }
        }
        return null;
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
            'sizes' => array_map(function(int $scale) {
                [$w, $h] = $this->levelSize($scale);
                return ['width' => $w, 'height' => $h];
            }, array_reverse($this->scaleFactors())),
            'tiles' => [[
                'width' => self::TILE,
                'height' => self::TILE,
                'scaleFactors' => $this->scaleFactors(),
            ]],
        ];
    }

    /**
     * Accepts "w," as well as "w,h": IIIF 2 clients send that form to level 0 services.
     *
     * @return array{0: int, 1: int|null}|null|false Null for "max", false when unsupported
     */
    private static function parseSize(string $size): array|null|false
    {
        if ($size === 'max') {
            return null;
        }
        if (!preg_match('/^(\d+),(\d*)$/', $size, $m)) {
            return false;
        }
        return [(int)$m[1], $m[2] === '' ? null : (int)$m[2]];
    }

    /**
     * Matches within a pixel, because clients round level sizes differently.
     *
     * @param array{0: int, 1: int|null} $requested
     */
    private static function sizeMatches(array $requested, int $width, int $height): bool
    {
        [$w, $h] = $requested;
        return abs($w - $width) <= 1 && ($h === null || abs($h - $height) <= 1);
    }
}
