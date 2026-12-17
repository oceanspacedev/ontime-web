<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="robots" content="noindex">
    <title>Tes Google Maps</title>
</head>
<body style="margin: 0;">
    {{-- Shown in an iframe by Pengaturan Sistem while it tests a key; see GoogleMapsCheckController. --}}
    <div id="map" style="width: 100%; height: 100vh; background: #e5e7eb;"></div>

    <script>
        (function () {
            const origin = window.location.origin;
            const reply = (message) => window.parent.postMessage(message, origin);
            let started = false;

            const loadMaps = (key) => new Promise((resolve, reject) => {
                const timer = setTimeout(() => reject(new Error('Waktu habis saat memuat Google Maps. Periksa koneksi internet.')), 15000);

                window.ontimeMapsCheckReady = () => {
                    clearTimeout(timer);
                    resolve();
                };

                const script = document.createElement('script');
                script.src = 'https://maps.googleapis.com/maps/api/js?key=' + encodeURIComponent(key)
                    + '&loading=async&language=id&region=ID&callback=ontimeMapsCheckReady';
                script.async = true;
                script.onerror = () => {
                    clearTimeout(timer);
                    reject(new Error('Script Google Maps gagal dimuat. Periksa koneksi internet.'));
                };
                document.head.appendChild(script);
            });

            const describe = (error) => {
                const text = String(error?.message || error || '');

                if (/billing/i.test(text)) {
                    return 'Billing Google Cloud belum aktif untuk project key ini.';
                }

                if (/not allowed|REQUEST_DENIED|not authorized|PERMISSION_DENIED|API_KEY|has not been used|disabled/i.test(text)) {
                    return 'Ditolak Google: API ini belum diaktifkan atau tidak diizinkan untuk key ini. (' + text + ')';
                }

                return text || 'Gagal tanpa keterangan.';
            };

            window.addEventListener('message', async (event) => {
                if (event.origin !== origin || event.data?.type !== 'ontime-maps-check' || started) {
                    return;
                }

                started = true;
                const result = { type: 'ontime-maps-check-result', maps: null, places: null, geocoding: null };
                const refused = 'Key ditolak: key salah, alamat panel ini belum diizinkan di key, atau Maps JavaScript API / billing belum aktif.';
                let authFailed = false;
                let onAuthFailure = () => {};
                window.gm_authFailure = () => {
                    authFailed = true;
                    onAuthFailure();
                };

                // A call to a refused API can wait forever; every step gets a deadline.
                const within = (promise, seconds, message) => Promise.race([
                    promise,
                    new Promise((resolve, reject) => setTimeout(() => reject(new Error(message)), seconds * 1000)),
                ]);

                try {
                    await loadMaps(event.data.key);
                    const { Map } = await google.maps.importLibrary('maps');

                    // The key is settled when the map finishes loading (accepted) or gm_authFailure fires (refused).
                    await within(new Promise((resolve, reject) => {
                        onAuthFailure = () => reject(new Error(refused));

                        if (authFailed) {
                            onAuthFailure();
                        }

                        const map = new Map(document.getElementById('map'), { center: { lat: -6.2088, lng: 106.8456 }, zoom: 12 });
                        map.addListener('tilesloaded', () => setTimeout(() => (authFailed ? onAuthFailure() : resolve()), 1500));
                    }), 20, 'Google Maps tidak memberi jawaban. Periksa koneksi internet lalu coba lagi.');

                    result.maps = { ok: true };
                } catch (error) {
                    result.maps = { ok: false, message: authFailed ? refused : describe(error) };
                }

                if (result.maps.ok) {
                    try {
                        const { Place } = await google.maps.importLibrary('places');
                        const { places } = await within(
                            Place.searchByText({ textQuery: 'Monas Jakarta', fields: ['location'], maxResultCount: 1 }),
                            15,
                            'Places API tidak menjawab (kemungkinan belum diaktifkan untuk key ini).',
                        );
                        result.places = places?.length ? { ok: true } : { ok: false, message: 'Tidak ada hasil untuk "Monas Jakarta".' };
                    } catch (error) {
                        result.places = { ok: false, message: describe(error) };
                    }

                    try {
                        const { Geocoder } = await google.maps.importLibrary('geocoding');
                        const { results } = await within(
                            new Geocoder().geocode({ location: { lat: -6.1754, lng: 106.8272 } }),
                            15,
                            'Geocoding API tidak menjawab (kemungkinan belum diaktifkan untuk key ini).',
                        );
                        result.geocoding = results?.length ? { ok: true } : { ok: false, message: 'Tidak ada alamat ditemukan.' };
                    } catch (error) {
                        result.geocoding = { ok: false, message: describe(error) };
                    }
                }

                // A refusal that arrived late still fails the whole key.
                if (authFailed) {
                    result.maps = { ok: false, message: refused };
                    result.places = null;
                    result.geocoding = null;
                }

                reply(result);
            });

            reply({ type: 'ontime-maps-check-ready' });
        })();
    </script>
</body>
</html>
