<?php

declare(strict_types=1);

namespace App\Attribution;

use App\Geo\BoundingBox;

/**
 * Exact Overpass adiff query of SPECIFICATION section 11.3.
 */
final class OverpassQuery
{
    public static function build(string $t1, string $t2, BoundingBox $box, int $timeoutS, int $maxsize): string
    {
        $s = sprintf('%.6F', $box->minLat);
        $w = sprintf('%.6F', $box->minLon);
        $n = sprintf('%.6F', $box->maxLat);
        $e = sprintf('%.6F', $box->maxLon);

        return <<<QL
[out:xml][timeout:{$timeoutS}][maxsize:{$maxsize}][adiff:"{$t1}","{$t2}"];
(
  way["highway"]({$s},{$w},{$n},{$e});
  way["route"="ferry"]({$s},{$w},{$n},{$e});
  node["barrier"]({$s},{$w},{$n},{$e});
  node["access"]({$s},{$w},{$n},{$e});
  node["bicycle"]({$s},{$w},{$n},{$e});
  relation["type"="restriction"]({$s},{$w},{$n},{$e});
);
out geom meta;
QL;
    }

    public static function hash(string $bboxJson, string $t1, string $t2): string
    {
        return hash('sha256', $bboxJson . '|' . $t1 . '|' . $t2);
    }
}
