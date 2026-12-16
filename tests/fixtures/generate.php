<?php

declare(strict_types=1);

/**
 * Regenerates the synthetic GPX fixtures in tests/fixtures/gpx (TEST_PLAN section 2).
 * Run from the project root: php tests/fixtures/generate.php
 *
 * The hostile files (xxe.gpx, billion_laughs.gpx) are written here as well so that everything
 * in the directory is reproducible. huge_points is produced by the tests themselves.
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/src/bootstrap.php';

use App\Tests\Support\GeoFactory;

$dir = __DIR__ . '/gpx';
if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
    fwrite(STDERR, "Cannot create {$dir}\n");
    exit(1);
}

$files = [];

$files['simple_line.gpx'] = GeoFactory::gpx11([GeoFactory::line(3000.0)], 'Gerade 3 km');
$files['loop_10km.gpx'] = GeoFactory::gpx11([GeoFactory::loop(10000.0)], 'Rundkurs 10 km');
$files['figure_eight.gpx'] = GeoFactory::gpx11([GeoFactory::figureEight()], 'Acht');
$files['out_and_back.gpx'] = GeoFactory::gpx11([GeoFactory::outAndBack(5000.0)], 'Hin und zurück');
$files['hairpins.gpx'] = GeoFactory::gpx11([GeoFactory::hairpins()], 'Serpentinen');
$files['spike.gpx'] = GeoFactory::gpx11([GeoFactory::spike()], 'Ausreißer');

$first = GeoFactory::dense([[0, 0], [2000, 0]]);
$second = GeoFactory::dense([[2800, 0], [4800, 0]]);
$files['multi_segment_gap.gpx'] = GeoFactory::gpx11([$first, $second], 'Zwei Segmente');

$files['gpx10.gpx'] = GeoFactory::gpx10(GeoFactory::line(2000.0));
$files['route_only.gpx'] = GeoFactory::gpxRouteOnly(GeoFactory::line(2000.0, 50.0));

$files['xxe.gpx'] = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE gpx [
  <!ENTITY xxe SYSTEM "file:///etc/passwd">
]>
<gpx version="1.1" creator="attacker" xmlns="http://www.topografix.com/GPX/1/1">
  <metadata><name>&xxe;</name></metadata>
  <trk><trkseg>
    <trkpt lat="39.6" lon="2.9"/>
    <trkpt lat="39.7" lon="2.9"/>
  </trkseg></trk>
</gpx>

XML;

$files['billion_laughs.gpx'] = <<<'XML'
<?xml version="1.0"?>
<!DOCTYPE gpx [
  <!ENTITY lol "lol">
  <!ENTITY lol1 "&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;">
  <!ENTITY lol2 "&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;">
  <!ENTITY lol3 "&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;">
  <!ENTITY lol4 "&lol3;&lol3;&lol3;&lol3;&lol3;&lol3;&lol3;&lol3;&lol3;&lol3;">
  <!ENTITY lol5 "&lol4;&lol4;&lol4;&lol4;&lol4;&lol4;&lol4;&lol4;&lol4;&lol4;">
  <!ENTITY lol6 "&lol5;&lol5;&lol5;&lol5;&lol5;&lol5;&lol5;&lol5;&lol5;&lol5;">
  <!ENTITY lol7 "&lol6;&lol6;&lol6;&lol6;&lol6;&lol6;&lol6;&lol6;&lol6;&lol6;">
  <!ENTITY lol8 "&lol7;&lol7;&lol7;&lol7;&lol7;&lol7;&lol7;&lol7;&lol7;&lol7;">
  <!ENTITY lol9 "&lol8;&lol8;&lol8;&lol8;&lol8;&lol8;&lol8;&lol8;&lol8;&lol8;">
]>
<gpx version="1.1" creator="attacker" xmlns="http://www.topografix.com/GPX/1/1">
  <metadata><name>&lol9;</name></metadata>
  <trk><trkseg>
    <trkpt lat="39.6" lon="2.9"/>
    <trkpt lat="39.7" lon="2.9"/>
  </trkseg></trk>
</gpx>

XML;

$files['not_gpx.xml'] = "<?xml version=\"1.0\"?>\n<feed><entry>kein GPX</entry></feed>\n";
$files['empty.gpx'] = '';

$bad = GeoFactory::dense([[0, 0], [2000, 0]], 100.0);
$badLines = explode("\n", GeoFactory::gpx11([$bad], 'Ungültig'));
$pointNo = 0;
foreach ($badLines as $i => $line) {
    if (str_contains($line, '<trkpt') && ++$pointNo === 4) {
        $badLines[$i] = (string) preg_replace('/lat="[^"]*"/', 'lat="91.000000"', $line);
    }
}
$files['bad_coords.gpx'] = implode("\n", $badLines);

foreach ($files as $name => $content) {
    file_put_contents($dir . '/' . $name, $content);
    echo sprintf("%-24s %8d bytes\n", $name, strlen($content));
}