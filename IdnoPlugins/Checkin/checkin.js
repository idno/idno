/*
 * The check-in form's place finding, in plain DOM JavaScript.
 *
 * The form works without this script: the place, address and position are fields the member can always fill in by hand. The script only helps. When the
 * member asks (the "Find my location" button, or by moving the marker of the map) it asks the browser for the position and the site for the name and
 * address of the place there, and fills the fields in. It never asks on its own, on a timer or as the member types: one request for each thing the member
 * does (the site passes it on to a place lookup server that allows no more, and keeps what it was told). The "Find this place" button looks up the address (or
 * the place) the member typed: one request when it is pressed, never as the member types.
 */
(function () {
    'use strict';

    var area = document.getElementById('geofields');
    if (!area) {
        return;
    }

    var lookupUrl = area.getAttribute('data-lookup-url') || '';
    var latField = document.getElementById('lat');
    var longField = document.getElementById('long');
    var placeField = document.getElementById('placename');
    var addressField = document.getElementById('user_address');
    var button = document.getElementById('checkin-locate');
    var searchButton = document.getElementById('checkin-search');
    var status = document.getElementById('checkin-status');
    var attribution = document.getElementById('checkin-attribution');
    var mapBox = document.getElementById('checkinMap');
    var asking = false;
    // what a lookup put in a field: a later lookup replaces that, and never what the member typed
    var filled = {place: '', address: ''};

    function message(name) {
        status.textContent = name ? (area.getAttribute('data-message-' + name) || '') : '';
    }

    function position() {
        var latitude = parseFloat(latField.value);
        var longitude = parseFloat(longField.value);
        if (!isFinite(latitude) || !isFinite(longitude) || Math.abs(latitude) > 90 || Math.abs(longitude) > 180) {
            return null;
        }
        return {latitude: latitude, longitude: longitude};
    }

    function round(value) {
        return String(Math.round(value * 1000000) / 1000000);
    }

    function setPosition(latitude, longitude) {
        latField.value = round(latitude);
        longField.value = round(longitude);
        showMap();
    }

    // The map is a help: it needs the map box the page draws (there is none when the site's administrator switched maps off), the map script, and a
    // position to show. The map library is loaded by the map script, from the site, and the tiles by this browser from the address the administrator chose.
    var handle = null;
    var drawing = false;

    function showMap() {
        var where = position();
        if (!mapBox || !where || !window.IdnoCheckinMap) {
            return;
        }
        mapBox.hidden = false;
        if (handle !== null) {
            handle.move(where.latitude, where.longitude);
        } else if (!drawing) {
            drawing = true;
            window.IdnoCheckinMap.draw(mapBox, where.latitude, where.longitude, {
                draggable: true,
                onMove: function (latitude, longitude) {
                    setPosition(latitude, longitude);
                    lookup();
                }
            }).then(function (drawn) {
                handle = drawn;
            }).catch(function () {
                drawing = false;
            });
        }
    }

    function fill(field, key, value) {
        if (value && (field.value === '' || field.value === filled[key])) {
            field.value = value;
            filled[key] = value;
        }
    }

    // One request, for the position in the fields, because the member asked
    function lookup() {
        var where = position();
        if (!where || lookupUrl === '' || asking) {
            return;
        }
        asking = true;
        message('looking');
        fetch(lookupUrl + '?lat=' + encodeURIComponent(latField.value) + '&long=' + encodeURIComponent(longField.value), {
            credentials: 'same-origin',
            headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'}
        }).then(function (response) {
            if (response.status === 429) {
                return {status: 'busy'};
            }
            return response.ok ? response.json() : {status: 'unavailable'};
        }).then(function (found) {
            if (found && found.status === 'ok') {
                fill(placeField, 'place', found.name);
                fill(addressField, 'address', found.display_name);
                if (attribution) {
                    attribution.hidden = false;
                }
                message('');
            } else {
                message(found && (found.status === 'off' || found.status === 'busy') ? found.status : 'unavailable');
            }
        }).catch(function () {
            message('unavailable');
        }).then(function () {
            asking = false;
        });
    }

    // One request, for the place or address typed in the fields, because the member pressed the button
    function search() {
        var text = (addressField.value.trim() !== '' ? addressField.value : placeField.value).trim();
        if (lookupUrl === '' || asking) {
            return;
        }
        if (text === '') {
            message('nothing');
            return;
        }
        asking = true;
        message('looking');
        fetch(lookupUrl + '?q=' + encodeURIComponent(text), {
            credentials: 'same-origin',
            headers: {'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json'}
        }).then(function (response) {
            if (response.status === 429) {
                return {status: 'busy'};
            }
            return response.ok ? response.json() : {status: 'unavailable'};
        }).then(function (found) {
            if (found && found.status === 'ok' && typeof found.latitude === 'number' && typeof found.longitude === 'number') {
                setPosition(found.latitude, found.longitude);
                fill(placeField, 'place', found.name);
                fill(addressField, 'address', found.display_name);
                if (attribution) {
                    attribution.hidden = false;
                }
                message('');
            } else {
                message(found && (found.status === 'off' || found.status === 'busy') ? found.status : 'unavailable');
            }
        }).catch(function () {
            message('unavailable');
        }).then(function () {
            asking = false;
        });
    }

    if (searchButton && lookupUrl !== '') {
        searchButton.hidden = false;
        searchButton.addEventListener('click', search);
    }

    if (button) {
        if (navigator.geolocation) {
            button.hidden = false;
            button.addEventListener('click', function () {
                message('locating');
                navigator.geolocation.getCurrentPosition(function (found) {
                    setPosition(found.coords.latitude, found.coords.longitude);
                    message('');
                    lookup();
                }, function () {
                    message('denied');
                }, {enableHighAccuracy: true, timeout: 10000});
            });
        }
    }

    // A position typed by hand moves the marker and nothing else: no request is made for it
    latField.addEventListener('change', showMap);
    longField.addEventListener('change', showMap);

    showMap();
}());
