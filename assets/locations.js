(function () {
    'use strict';

    var SA_CENTER = [-28.4793, 24.6727];
    var SA_ZOOM = 5;

    function hasLeaflet() {
        return typeof window.L !== 'undefined' && typeof window.L.map === 'function';
    }

    function addOsmTiles(map) {
        window.L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap contributors'
        }).addTo(map);
    }

    function initPickers() {
        var pickers = document.querySelectorAll('[data-location-picker]');
        pickers.forEach(function (container) {
            var mapEl = container.querySelector('[data-picker-map]');
            var latInput = container.querySelector('input[name="latitude"]');
            var lngInput = container.querySelector('input[name="longitude"]');
            var accInput = container.querySelector('input[name="accuracy_meters"]');
            var gpsBtn = container.querySelector('[data-use-gps]');
            var clearBtn = container.querySelector('[data-clear-gps]');
            var statusEl = container.querySelector('[data-gps-status]');

            var map = null;
            var marker = null;

            function setStatus(msg, isError) {
                if (!statusEl) return;
                statusEl.textContent = msg;
                statusEl.className = isError ? 'gps-status is-error' : 'gps-status';
            }

            function syncMarker(lat, lng, accuracy, zoom) {
                if (!map) return;
                if (marker) {
                    marker.setLatLng([lat, lng]);
                } else {
                    marker = window.L.marker([lat, lng], { draggable: true }).addTo(map);
                    marker.on('dragend', function () {
                        var pos = marker.getLatLng();
                        latInput.value = pos.lat.toFixed(6);
                        lngInput.value = pos.lng.toFixed(6);
                        if (accInput) accInput.value = '';
                        setStatus('Pinned at ' + pos.lat.toFixed(5) + ', ' + pos.lng.toFixed(5), false);
                    });
                }
                if (zoom) {
                    map.setView([lat, lng], zoom);
                }
            }

            if (mapEl && hasLeaflet()) {
                var initLat = parseFloat(latInput && latInput.value ? latInput.value : '');
                var initLng = parseFloat(lngInput && lngInput.value ? lngInput.value : '');
                var hasInit = !isNaN(initLat) && !isNaN(initLng);

                map = window.L.map(mapEl).setView(
                    hasInit ? [initLat, initLng] : SA_CENTER,
                    hasInit ? 14 : SA_ZOOM
                );
                addOsmTiles(map);

                if (hasInit) {
                    syncMarker(initLat, initLng, null, 14);
                }

                map.on('click', function (ev) {
                    var lat = ev.latlng.lat.toFixed(6);
                    var lng = ev.latlng.lng.toFixed(6);
                    latInput.value = lat;
                    lngInput.value = lng;
                    if (accInput) accInput.value = '';
                    syncMarker(parseFloat(lat), parseFloat(lng), null, null);
                    setStatus('Pinned on map: ' + lat + ', ' + lng, false);
                });
            } else if (mapEl) {
                mapEl.innerHTML = '<div class="map-fallback">Interactive map tiles unavailable offline. Use GPS or enter coordinates manually below.</div>';
            }

            if (latInput && lngInput) {
                var onManual = function () {
                    var lat = parseFloat(latInput.value);
                    var lng = parseFloat(lngInput.value);
                    if (!isNaN(lat) && !isNaN(lng) && lat >= -90 && lat <= 90 && lng >= -180 && lng <= 180) {
                        syncMarker(lat, lng, null, 14);
                    }
                };
                latInput.addEventListener('change', onManual);
                lngInput.addEventListener('change', onManual);
            }

            if (gpsBtn) {
                gpsBtn.addEventListener('click', function () {
                    if (!navigator.geolocation) {
                        setStatus('Browser geolocation is not supported in this browser.', true);
                        return;
                    }
                    setStatus('Requesting device GPS position…', false);
                    navigator.geolocation.getCurrentPosition(
                        function (pos) {
                            var lat = pos.coords.latitude.toFixed(6);
                            var lng = pos.coords.longitude.toFixed(6);
                            var acc = Math.round(pos.coords.accuracy || 0);
                            latInput.value = lat;
                            lngInput.value = lng;
                            if (accInput) accInput.value = acc > 0 ? String(acc) : '';
                            syncMarker(parseFloat(lat), parseFloat(lng), acc, 15);
                            setStatus('GPS captured (±' + acc + ' m accuracy).', false);
                        },
                        function (err) {
                            setStatus('Unable to read GPS: ' + err.message, true);
                        },
                        { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 }
                    );
                });
            }

            if (clearBtn) {
                clearBtn.addEventListener('click', function () {
                    latInput.value = '';
                    lngInput.value = '';
                    if (accInput) accInput.value = '';
                    if (marker && map) {
                        map.removeLayer(marker);
                        marker = null;
                        map.setView(SA_CENTER, SA_ZOOM);
                    }
                    setStatus('Location pin cleared.', false);
                });
            }
        });
    }

    function initCaseMaps() {
        var maps = document.querySelectorAll('[data-location-map]');
        maps.forEach(function (mapEl) {
            var raw = mapEl.getAttribute('data-locations') || '[]';
            var items = [];
            try {
                items = JSON.parse(raw);
            } catch (e) {
                items = [];
            }

            if (!hasLeaflet()) {
                mapEl.innerHTML = '<div class="map-fallback">Map tiles unavailable offline. Use the coordinate links below to view positions in Maps.</div>';
                return;
            }

            var map = window.L.map(mapEl).setView(SA_CENTER, SA_ZOOM);
            addOsmTiles(map);

            if (!items.length) {
                return;
            }

            var bounds = [];
            var pathPoints = [];
            var latestMarker = null;
            var colors = {
                last_known: '#2559d6',
                owner_checkin: '#16724f',
                finder_sighting: '#b45309',
                investigator_note: '#663399',
                enrolled_ping: '#16724f'
            };

            items.slice().reverse().forEach(function (item) {
                var lat = parseFloat(item.latitude);
                var lng = parseFloat(item.longitude);
                if (isNaN(lat) || isNaN(lng)) return;

                var color = colors[item.source_type] || '#2559d6';
                var circle = window.L.circleMarker([lat, lng], {
                    radius: 9,
                    color: '#ffffff',
                    weight: 2,
                    fillColor: color,
                    fillOpacity: 0.92
                }).addTo(map);

                var popupParts = [
                    '<strong>' + escapeHtml(item.source_label || item.source_type) + '</strong>',
                    escapeHtml(item.recorded_at_formatted || item.recorded_at || '')
                ];
                if (item.location_label) {
                    popupParts.push(escapeHtml(item.location_label));
                }
                if (item.accuracy_meters) {
                    popupParts.push('Accuracy: ±' + escapeHtml(String(item.accuracy_meters)) + ' m');
                }
                if (item.notes) {
                    popupParts.push(escapeHtml(item.notes));
                }
                circle.bindPopup(popupParts.join('<br>'));
                latestMarker = circle;

                bounds.push([lat, lng]);
                pathPoints.push([lat, lng]);
            });

            if (pathPoints.length > 1) {
                window.L.polyline(pathPoints, {
                    color: '#2559d6',
                    weight: 2,
                    dashArray: '5, 6',
                    opacity: 0.65,
                    interactive: false
                }).addTo(map);
            }

            if (bounds.length === 1) {
                map.setView(bounds[0], 15);
            } else if (bounds.length > 1) {
                map.fitBounds(bounds, { padding: [32, 32], maxZoom: 17 });
            }

            if (latestMarker) {
                latestMarker.bringToFront();
            }
        });
    }

    function initCheckinPage() {
        var form = document.querySelector('[data-checkin-form]');
        if (!form) return;

        var reportSelect = form.querySelector('select[name="report_id"]');
        var labelInput = form.querySelector('input[name="location_label"]');
        var notesInput = form.querySelector('textarea[name="notes"]');
        var csrfInput = form.querySelector('input[name="_csrf"]');
        var singleBtn = form.querySelector('[data-checkin-once]');
        var watchBtn = form.querySelector('[data-checkin-watch]');
        var statusEl = form.querySelector('[data-checkin-status]');
        var logList = document.querySelector('[data-checkin-log]');

        var watchId = null;
        var lastSentAt = 0;

        function setStatus(msg, isError) {
            if (!statusEl) return;
            statusEl.textContent = msg;
            statusEl.className = isError ? 'gps-status is-error' : 'gps-status';
        }

        function appendLog(text) {
            if (!logList) return;
            var li = document.createElement('li');
            li.textContent = text;
            logList.prepend(li);
        }

        function sendPosition(pos) {
            var reportId = reportSelect ? reportSelect.value : '';
            if (!reportId) {
                setStatus('Select a case first.', true);
                return;
            }

            var payload = new FormData();
            payload.append('_csrf', csrfInput ? csrfInput.value : '');
            payload.append('ajax', '1');
            payload.append('report_id', reportId);
            payload.append('latitude', pos.coords.latitude.toFixed(6));
            payload.append('longitude', pos.coords.longitude.toFixed(6));
            payload.append('accuracy_meters', String(Math.round(pos.coords.accuracy || 0)));
            payload.append('location_label', labelInput ? labelInput.value : '');
            payload.append('notes', notesInput ? notesInput.value : '');

            fetch(form.getAttribute('action') || window.location.href, {
                method: 'POST',
                body: payload,
                credentials: 'same-origin'
            })
                .then(function (r) { return r.json(); })
                .then(function (data) {
                    if (data && data.ok) {
                        var nowStr = new Date().toLocaleTimeString();
                        setStatus('Position recorded at ' + nowStr + ' (' + pos.coords.latitude.toFixed(5) + ', ' + pos.coords.longitude.toFixed(5) + ', ±' + Math.round(pos.coords.accuracy || 0) + ' m).', false);
                        appendLog(nowStr + ' — ' + pos.coords.latitude.toFixed(5) + ', ' + pos.coords.longitude.toFixed(5) + ' (±' + Math.round(pos.coords.accuracy || 0) + ' m)');
                    } else {
                        setStatus((data && data.error) || 'Failed to record position.', true);
                    }
                })
                .catch(function () {
                    setStatus('Network error while recording position.', true);
                });
        }

        if (singleBtn) {
            singleBtn.addEventListener('click', function () {
                if (!navigator.geolocation) {
                    setStatus('Browser geolocation is not supported.', true);
                    return;
                }
                setStatus('Capturing GPS position…', false);
                navigator.geolocation.getCurrentPosition(
                    sendPosition,
                    function (err) { setStatus('GPS error: ' + err.message, true); },
                    { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 }
                );
            });
        }

        if (watchBtn) {
            watchBtn.addEventListener('click', function () {
                if (watchId !== null) {
                    navigator.geolocation.clearWatch(watchId);
                    watchId = null;
                    watchBtn.textContent = 'Start live tab check-in';
                    setStatus('Live check-in stopped.', false);
                    return;
                }
                if (!navigator.geolocation) {
                    setStatus('Browser geolocation is not supported.', true);
                    return;
                }
                watchBtn.textContent = 'Stop live tab check-in';
                setStatus('Live tab check-in active (updates at most every 20 seconds while tab remains open)…', false);
                watchId = navigator.geolocation.watchPosition(
                    function (pos) {
                        var now = Date.now();
                        if (now - lastSentAt >= 20000) {
                            lastSentAt = now;
                            sendPosition(pos);
                        }
                    },
                    function (err) { setStatus('GPS error: ' + err.message, true); },
                    { enableHighAccuracy: true, timeout: 15000, maximumAge: 5000 }
                );
            });
        }
    }

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function initDevicePingButtons() {
        var buttons = document.querySelectorAll('[data-device-ping-btn]');
        buttons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                if (!navigator.geolocation) {
                    alert('Browser geolocation is not supported in this browser.');
                    return;
                }
                var originalText = btn.textContent;
                btn.disabled = true;
                btn.textContent = 'Locating…';

                navigator.geolocation.getCurrentPosition(
                    function (pos) {
                        var payload = new FormData();
                        payload.append('_csrf', btn.getAttribute('data-csrf') || '');
                        payload.append('action', 'ping_browser_gps');
                        payload.append('ajax', '1');
                        payload.append('enrolled_device_id', btn.getAttribute('data-device-id') || '');
                        payload.append('latitude', pos.coords.latitude.toFixed(6));
                        payload.append('longitude', pos.coords.longitude.toFixed(6));
                        payload.append('accuracy_meters', String(Math.round(pos.coords.accuracy || 0)));

                        fetch(window.location.href, {
                            method: 'POST',
                            body: payload,
                            credentials: 'same-origin'
                        })
                            .then(function (r) { return r.json(); })
                            .then(function (data) {
                                if (data && data.ok) {
                                    window.location.reload();
                                } else {
                                    btn.disabled = false;
                                    btn.textContent = originalText;
                                    alert((data && data.error) || 'Could not record device position.');
                                }
                            })
                            .catch(function () {
                                btn.disabled = false;
                                btn.textContent = originalText;
                                alert('Network error while recording position.');
                            });
                    },
                    function (err) {
                        btn.disabled = false;
                        btn.textContent = originalText;
                        alert('Location permission denied or unavailable: ' + err.message);
                    },
                    { enableHighAccuracy: true, timeout: 12000, maximumAge: 0 }
                );
            });
        });

        var autoBanner = document.querySelector('[data-signedin-location-banner]');
        if (autoBanner && navigator.geolocation) {
            var enableBtn = autoBanner.querySelector('[data-grant-browser-location]');
            var statusEl = autoBanner.querySelector('[data-banner-gps-status]');
            var deviceSelect = autoBanner.querySelector('select[name="enrolled_device_id"]');
            var csrfVal = autoBanner.getAttribute('data-csrf') || '';
            var postUrl = autoBanner.getAttribute('data-post-url') || '';

            function sendSignedInLocation(silent) {
                var edId = deviceSelect ? deviceSelect.value : autoBanner.getAttribute('data-default-device-id');
                if (!edId) return;
                navigator.geolocation.getCurrentPosition(
                    function (pos) {
                        var payload = new FormData();
                        payload.append('_csrf', csrfVal);
                        payload.append('action', 'ping_browser_gps');
                        payload.append('ajax', '1');
                        payload.append('enrolled_device_id', edId);
                        payload.append('latitude', pos.coords.latitude.toFixed(6));
                        payload.append('longitude', pos.coords.longitude.toFixed(6));
                        payload.append('accuracy_meters', String(Math.round(pos.coords.accuracy || 0)));

                        fetch(postUrl, { method: 'POST', body: payload, credentials: 'same-origin' })
                            .then(function (r) { return r.json(); })
                            .then(function (data) {
                                if (data && data.ok && statusEl) {
                                    statusEl.textContent = 'Signed-in position updated (' + pos.coords.latitude.toFixed(5) + ', ' + pos.coords.longitude.toFixed(5) + ').';
                                    statusEl.className = 'gps-status';
                                } else if (!silent && statusEl) {
                                    statusEl.textContent = (data && data.error) || 'Unable to update location.';
                                    statusEl.className = 'gps-status is-error';
                                }
                            });
                    },
                    function (err) {
                        if (!silent && statusEl) {
                            statusEl.textContent = 'Location permission denied or unavailable: ' + err.message;
                            statusEl.className = 'gps-status is-error';
                        }
                    },
                    { enableHighAccuracy: true, timeout: 10000, maximumAge: 30000 }
                );
            }

            if (enableBtn) {
                enableBtn.addEventListener('click', function () {
                    if (statusEl) statusEl.textContent = 'Requesting browser location permission…';
                    sendSignedInLocation(false);
                });
            }

            if (autoBanner.getAttribute('data-auto-ping') === '1' && navigator.permissions && navigator.permissions.query) {
                navigator.permissions.query({ name: 'geolocation' }).then(function (perm) {
                    if (perm.state === 'granted') {
                        sendSignedInLocation(true);
                    }
                }).catch(function () {});
            }
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        initPickers();
        initCaseMaps();
        initCheckinPage();
        initDevicePingButtons();
    });
})();
