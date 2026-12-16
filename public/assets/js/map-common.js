(function (global) {
    'use strict';

    var TILE_URL = 'https://tile.openstreetmap.org/{z}/{x}/{y}.png';

    // Creates a Leaflet map with the OSM base layer. Tiles are only requested for the visible viewport.
    function create(element) {
        var map = global.L.map(element, { zoomControl: true, attributionControl: true });
        global.L.tileLayer(TILE_URL, {
            maxZoom: 19,
            attribution: '\u00a9 <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>-Mitwirkende'
        }).addTo(map);
        return map;
    }

    function addLine(map, latlngs, options) {
        return global.L.polyline(latlngs, options).addTo(map);
    }

    global.OrmMap = { create: create, addLine: addLine };
})(window);
