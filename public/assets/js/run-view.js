(function () {
    'use strict';

    var element = document.getElementById('run-map');
    if (!element || !window.L || !window.OrmMap || !window.OrmPolyline) {
        return;
    }

    var runId = element.getAttribute('data-run-id');
    if (!runId) {
        return;
    }

    var map = window.OrmMap.create(element);
    var layerGroup = window.L.layerGroup().addTo(map);
    var fitted = false;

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

    function popupText(text) {
        var node = document.createElement('div');
        node.appendChild(document.createTextNode(text));
        return node;
    }

    function draw(data) {
        layerGroup.clearLayers();
        var bounds = null;

        function add(encoded, options, label) {
            var latlngs = decode(encoded);
            if (latlngs.length < 2) {
                return;
            }
            var line = window.L.polyline(latlngs, options);
            if (label) {
                line.bindPopup(popupText(label));
            }
            layerGroup.addLayer(line);
            bounds = bounds ? bounds.extend(line.getBounds()) : line.getBounds();
        }

        add(data.gpx, { color: '#6b7280', weight: 3, dashArray: '6 6' }, 'GPX');
        add(data.reference, { color: '#1f5fbf', weight: 4 }, 'Referenz');
        add(data.current, { color: '#ea580c', weight: 3 }, 'Lauf');

        (data.deviations || []).forEach(function (d) {
            add(d.ref_part, { color: '#dc2626', weight: 6, opacity: 0.5 }, 'Abweichung Referenz');
            add(d.cur_part, { color: '#c026d3', weight: 4 }, 'Abweichung aktuell');
        });

        (data.waypoints || []).forEach(function (wp, index) {
            var marker = window.L.circleMarker([wp.lat, wp.lon], {
                radius: 6,
                color: '#fff',
                weight: 1,
                fillColor: wp.suspicious ? '#b91c1c' : (wp.risky ? '#ca8a04' : '#1f5fbf'),
                fillOpacity: 1
            });
            marker.bindPopup(popupText('Stützpunkt ' + (index + 1)));
            layerGroup.addLayer(marker);
            bounds = bounds ? bounds.extend(marker.getLatLng()) : window.L.latLngBounds([marker.getLatLng()]);
        });

        if (bounds && !fitted) {
            map.fitBounds(bounds, { padding: [20, 20] });
            fitted = true;
        }

        return data.status;
    }

    function active(status) {
        return status === 'queued' || status === 'probing' || status === 'routing'
            || status === 'comparing' || status === 'attributing';
    }

    function load() {
        fetch('/api/runs/' + encodeURIComponent(runId) + '/map', { credentials: 'same-origin' })
            .then(function (res) {
                if (!res.ok) {
                    throw new Error('map load failed');
                }
                return res.json();
            })
            .then(function (data) {
                var status = draw(data);
                if (active(status)) {
                    window.setTimeout(load, 5000);
                }
            })
            .catch(function () {
                // keep the empty map; forms still work without JS polling
            });
    }

    load();
})();
