(function () {
    'use strict';

    var element = document.getElementById('setup-map');
    var list = document.getElementById('waypoint-list');
    var field = document.getElementById('waypoints-field');
    var form = document.getElementById('waypoint-save-form');
    if (!element || !window.L || !window.OrmMap || !window.OrmPolyline) {
        return;
    }

    var waypoints = [];
    try {
        waypoints = JSON.parse(element.getAttribute('data-waypoints') || '[]');
    } catch (e) {
        waypoints = [];
    }
    if (!Array.isArray(waypoints)) {
        waypoints = [];
    }

    var map = window.OrmMap.create(element);
    var bounds = [];
    var markers = [];
    var selectedLeg = Math.max(0, waypoints.length - 2);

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

    function addLine(encoded, options) {
        var latlngs = decode(encoded);
        if (latlngs.length < 2) {
            return null;
        }
        var line = window.OrmMap.addLine(map, latlngs, options);
        bounds.push(line.getBounds());
        return line;
    }

    addLine(element.getAttribute('data-gpx') || '', { color: '#6b7280', weight: 3, dashArray: '6 6' });
    addLine(element.getAttribute('data-candidate') || '', { color: '#1f5fbf', weight: 4 });

    function colorFor(wp) {
        if (wp.suspicious) {
            return '#b91c1c';
        }
        if (wp.risky) {
            return '#ca8a04';
        }
        return '#1f5fbf';
    }

    function syncField() {
        if (!field) {
            return;
        }
        var payload = waypoints.map(function (wp) {
            return {
                lat: wp.lat,
                lon: wp.lon,
                locked: !!wp.locked
            };
        });
        field.value = JSON.stringify(payload);
    }

    function renderList() {
        if (!list) {
            return;
        }
        while (list.firstChild) {
            list.removeChild(list.firstChild);
        }
        waypoints.forEach(function (wp, index) {
            var li = document.createElement('li');
            if (index > 0 && index < waypoints.length) {
                var legIdx = index - 1;
                if (legIdx === selectedLeg) {
                    li.className = 'waypoint-leg-selected';
                }
            }
            li.tabIndex = 0;
            var text = document.createTextNode(
                (index + 1) + ': ' +
                Number(wp.lat).toFixed(5) + ', ' + Number(wp.lon).toFixed(5) +
                (wp.locked ? ' (fixiert)' : '') +
                (wp.risky ? ' ⚠' : '') +
                (wp.suspicious ? ' ✕' : '')
            );
            li.appendChild(text);
            li.addEventListener('click', function (ev) {
                if (ev.target && ev.target.tagName === 'BUTTON') {
                    return;
                }
                if (index === 0) {
                    selectedLeg = 0;
                } else if (index === waypoints.length - 1) {
                    selectedLeg = Math.max(0, waypoints.length - 2);
                } else {
                    selectedLeg = index - 1;
                }
                renderList();
            });
            if (!wp.locked && waypoints.length > 2) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'link-button';
                btn.appendChild(document.createTextNode(' Entfernen'));
                btn.addEventListener('click', function () {
                    waypoints.splice(index, 1);
                    redrawMarkers();
                    renderList();
                    syncField();
                });
                li.appendChild(btn);
            }
            list.appendChild(li);
        });
    }

    function redrawMarkers() {
        markers.forEach(function (m) {
            map.removeLayer(m);
        });
        markers = [];
        waypoints.forEach(function (wp, index) {
            var marker = window.L.circleMarker([wp.lat, wp.lon], {
                radius: 7,
                color: '#fff',
                weight: 2,
                fillColor: colorFor(wp),
                fillOpacity: 1,
                draggable: false
            });
            var label = document.createElement('div');
            label.appendChild(document.createTextNode('Stützpunkt ' + (index + 1)));
            marker.bindPopup(label);
            marker.on('click', function () {
                // drag via map click move: shift-click to move selected
            });
            marker.on('mousedown', function (ev) {
                if (!map.dragging) {
                    return;
                }
                map.dragging.disable();
                function onMove(e) {
                    var ll = e.latlng;
                    wp.lat = ll.lat;
                    wp.lon = ll.lng;
                    marker.setLatLng(ll);
                }
                function onUp() {
                    map.off('mousemove', onMove);
                    map.off('mouseup', onUp);
                    map.dragging.enable();
                    renderList();
                    syncField();
                }
                map.on('mousemove', onMove);
                map.on('mouseup', onUp);
                if (ev.originalEvent && ev.originalEvent.preventDefault) {
                    ev.originalEvent.preventDefault();
                }
            });
            marker.addTo(map);
            markers.push(marker);
            bounds.push(window.L.latLngBounds([marker.getLatLng()]));
        });
    }

    map.on('click', function (e) {
        if (!e.originalEvent || !e.originalEvent.shiftKey) {
            return;
        }
        var insertAt = Math.max(1, Math.min(selectedLeg + 1, waypoints.length - 1));
        waypoints.splice(insertAt, 0, {
            lat: e.latlng.lat,
            lon: e.latlng.lng,
            locked: false,
            risky: false,
            suspicious: false
        });
        redrawMarkers();
        renderList();
        syncField();
    });

    redrawMarkers();
    renderList();
    syncField();

    if (bounds.length > 0) {
        var union = bounds[0];
        for (var i = 1; i < bounds.length; i++) {
            union = union.extend(bounds[i]);
        }
        map.fitBounds(union, { padding: [20, 20] });
    }

    if (form) {
        form.addEventListener('submit', function () {
            syncField();
        });
    }

    var hint = document.createElement('p');
    hint.className = 'muted';
    hint.appendChild(document.createTextNode(
        'Marker ziehen zum Verschieben. Stützpunkt in der Liste anklicken wählt die Teilstrecke. Umschalt+Klick fügt dort einen Stützpunkt ein.'
    ));
    if (element.parentNode) {
        element.parentNode.insertBefore(hint, element.nextSibling);
    }
})();
