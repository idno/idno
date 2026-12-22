/*
 * The maps of check-ins, in plain DOM JavaScript.
 *
 * A page that draws a map has a box with `data-checkin-map`, the tile address (`data-tiles`, a tile URL template the site's administrator chose) and where
 * the map library's files are (`data-leaflet-js`, `data-leaflet-css`). The library is loaded only when such a box is on the page, and only once. A box with a
 * latitude and longitude is drawn at once, with a marker; the check-in form draws its own box with IdnoCheckinMap.draw() when it has a position. The tiles
 * are asked for by the visitor's browser from the tile address, which therefore sees the visitor's address and the area of the map.
 */
(function () {
    'use strict';

    // The credit's words come from the page: `data-credit` is the translated sentence with %s where OpenStreetMap's name goes; a page that leaves it out still names the map's source.
    var OPENSTREETMAP = '<a href="https://www.openstreetmap.org/copyright" rel="noopener">OpenStreetMap</a>';
    var loading = null;

    // OpenStreetMap's own tiles (the box has no `data-attribution`) carry its attribution; another tile source shows the administrator's words (plain text, none when empty).
    function attributionOf(box) {
        var text = document.createElement('span');
        if (!box.hasAttribute('data-attribution')) {
            text.textContent = box.getAttribute('data-credit') || '\u00a9 %s';
            return text.innerHTML.replace('%s', OPENSTREETMAP);
        }
        text.textContent = box.getAttribute('data-attribution') || '';
        return text.innerHTML;
    }

    function load(box) {
        // The library is there when its `map` is: another script's global of the same name is not it
        if (window.L && typeof window.L.map === 'function') {
            return Promise.resolve(window.L);
        }
        if (loading === null) {
            loading = new Promise(function (resolve, reject) {
                var style = document.createElement('link');
                style.rel = 'stylesheet';
                style.href = box.getAttribute('data-leaflet-css') || '';
                document.head.appendChild(style);
                var script = document.createElement('script');
                script.src = box.getAttribute('data-leaflet-js') || '';
                script.onload = function () {
                    resolve(window.L);
                };
                script.onerror = reject;
                document.head.appendChild(script);
            });
        }
        return loading;
    }

    // Draws a map in the box at a position. Resolves to {move(latitude, longitude)}, or never when the map cannot be drawn (the page works without it).
    function draw(box, latitude, longitude, options) {
        options = options || {};
        var tiles = box.getAttribute('data-tiles') || '';
        if (tiles === '') {
            return new Promise(function () {});
        }
        return load(box).then(function (L) {
            var script = (box.getAttribute('data-leaflet-js') || '').replace(/leaflet[^\/]*\.js.*$/, '');
            if (L.Icon && L.Icon.Default && script !== '') {
                L.Icon.Default.imagePath = script + 'images';
            }
            var map = L.map(box, options.draggable ? {} : {touchZoom: false, scrollWheelZoom: false});
            L.tileLayer(tiles, {attribution: attributionOf(box), maxZoom: 19}).addTo(map);
            var marker = L.marker([latitude, longitude], {draggable: !!options.draggable}).addTo(map);
            if (options.draggable && options.onMove) {
                marker.on('dragend', function () {
                    var moved = marker.getLatLng();
                    options.onMove(moved.lat, moved.lng);
                });
            }
            if (!options.draggable) {
                map.doubleClickZoom.disable();
            }
            map.setView([latitude, longitude], options.draggable ? 15 : 16);

            return {
                move: function (newLatitude, newLongitude) {
                    marker.setLatLng([newLatitude, newLongitude]);
                    map.setView([newLatitude, newLongitude], 15);
                }
            };
        });
    }

    window.IdnoCheckinMap = {draw: draw};

    var boxes = document.querySelectorAll('[data-checkin-map][data-latitude]');
    for (var i = 0; i < boxes.length; i++) {
        var latitude = parseFloat(boxes[i].getAttribute('data-latitude'));
        var longitude = parseFloat(boxes[i].getAttribute('data-longitude'));
        if (isFinite(latitude) && isFinite(longitude)) {
            draw(boxes[i], latitude, longitude, {}).catch(function () {});
        }
    }
}());
