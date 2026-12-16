(function () {
    'use strict';

    var element = document.getElementById('route-map');
    if (!element || !window.L || !window.OrmMap || !window.OrmPolyline) {
        return;
    }

    var map = window.OrmMap.create(element);
    var bounds = null;

    function decode(encoded) {
        if (!encoded) {
            return [];
        }
        try {
            return window.OrmPolyline.decode(encoded);
        } catch (e) {
            return [];
        }
    }

    function add(encoded, options) {
        var latlngs = decode(encoded);
        if (latlngs.length < 2) {
            return;
        }
        var line = window.OrmMap.addLine(map, latlngs, options);
        bounds = bounds ? bounds.extend(line.getBounds()) : line.getBounds();
    }

    add(element.getAttribute('data-geometry') || '', { color: '#6b7280', weight: 3, dashArray: '6 6' });

    var routeId = element.getAttribute('data-route-id');
    if (!routeId) {
        if (bounds) {
            map.fitBounds(bounds, { padding: [20, 20] });
        }
        return;
    }

    fetch('/api/routes/' + encodeURIComponent(routeId) + '/map', { credentials: 'same-origin' })
        .then(function (res) {
            if (!res.ok) {
                throw new Error('map load failed');
            }
            return res.json();
        })
        .then(function (data) {
            add(data.reference, { color: '#1f5fbf', weight: 4 });
            add(data.current, { color: '#ea580c', weight: 3 });
            (data.waypoints || []).forEach(function (wp, index) {
                var marker = window.L.circleMarker([wp.lat, wp.lon], {
                    radius: 6,
                    color: '#fff',
                    weight: 1,
                    fillColor: wp.suspicious ? '#b91c1c' : (wp.risky ? '#ca8a04' : '#1f5fbf'),
                    fillOpacity: 1
                });
                var node = document.createElement('div');
                node.appendChild(document.createTextNode('Stützpunkt ' + (index + 1)));
                marker.bindPopup(node);
                marker.addTo(map);
                bounds = bounds ? bounds.extend(marker.getLatLng()) : window.L.latLngBounds([marker.getLatLng()]);
            });
            if (bounds) {
                map.fitBounds(bounds, { padding: [20, 20] });
            }
        })
        .catch(function () {
            if (bounds) {
                map.fitBounds(bounds, { padding: [20, 20] });
            }
        });
})();
