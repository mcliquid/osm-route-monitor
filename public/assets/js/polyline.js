(function (global) {
    'use strict';

    // Encoded Polyline decoder, precision 6 (counterpart of App\Geo\Polyline in PHP).
    function decode(encoded) {
        var points = [];
        var index = 0;
        var lat = 0;
        var lon = 0;

        function next() {
            var result = 0;
            var shift = 0;
            var byte;
            do {
                if (index >= encoded.length) {
                    throw new Error('Malformed polyline');
                }
                byte = encoded.charCodeAt(index++) - 63;
                result += (byte & 0x1f) * Math.pow(2, shift);
                shift += 5;
            } while (byte >= 0x20);
            return (result % 2 === 1) ? -(result + 1) / 2 : result / 2;
        }

        while (index < encoded.length) {
            lat += next();
            lon += next();
            points.push([lat / 1e6, lon / 1e6]);
        }
        return points;
    }

    global.OrmPolyline = { decode: decode };
})(window);
