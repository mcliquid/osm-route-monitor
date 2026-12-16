(function () {
    'use strict';

    var element = document.getElementById('finding-map');
    if (!element || !window.L || !window.OrmMap || !window.OrmPolyline) {
        return;
    }

    var findingId = element.getAttribute('data-finding-id');
    if (!findingId) {
        return;
    }

    var map = window.OrmMap.create(element);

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

    function addLine(encoded, options, label, bounds) {
        var latlngs = decode(encoded);
        if (latlngs.length < 2) {
            return bounds;
        }
        var line = window.OrmMap.addLine(map, latlngs, options);
        if (label) {
            line.bindPopup(popupText(label));
        }
        return bounds ? bounds.extend(line.getBounds()) : line.getBounds();
    }

    function addGeomParts(encoded, options, label, bounds) {
        if (!encoded) {
            return bounds;
        }
        encoded.split(' ').forEach(function (part) {
            bounds = addLine(part, options, label, bounds);
        });
        return bounds;
    }

    fetch('/api/findings/' + encodeURIComponent(findingId) + '/map', { credentials: 'same-origin' })
        .then(function (res) {
            if (!res.ok) {
                throw new Error('map load failed');
            }
            return res.json();
        })
        .then(function (data) {
            var bounds = null;
            bounds = addLine(data.ref_part, { color: '#dc2626', weight: 6, opacity: 0.55 }, 'Referenzteil', bounds);
            bounds = addLine(data.cur_part, { color: '#c026d3', weight: 4 }, 'Aktueller Teil', bounds);

            (data.candidates || []).forEach(function (c) {
                var label = c.osm_type + '/' + c.osm_id + ' (' + c.action + ')';
                if (c.action === 'delete') {
                    bounds = addGeomParts(c.old_geometry, { color: '#b91c1c', weight: 3, dashArray: '4 4' }, label, bounds);
                } else {
                    bounds = addGeomParts(c.old_geometry, { color: '#6b7280', weight: 2, dashArray: '4 4' }, label + ' alt', bounds);
                    bounds = addGeomParts(c.new_geometry, { color: '#15803d', weight: 3 }, label + ' neu', bounds);
                }
            });

            if (bounds) {
                map.fitBounds(bounds, { padding: [24, 24] });
            }
        })
        .catch(function () {
            // leave blank map
        });
})();
