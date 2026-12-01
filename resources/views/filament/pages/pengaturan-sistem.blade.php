<x-filament-panels::page>
    {{--
        "Tes Koneksi" tries the typed key in a hidden iframe on this panel's own address (Google limits a
        browser key to the websites set for it), then "Simpan" opens for that exact key. An empty key can
        always be saved: it switches back to .env or OpenStreetMap.
    --}}
    <div
        x-data="{
            checkUrl: @js(route('google-maps-check')),
            status: 'idle',
            testedKey: null,
            result: null,
            get currentKey() {
                return ($wire.data?.google_maps_api_key ?? '').trim();
            },
            get passed() {
                return this.status === 'done' && this.testedKey === this.currentKey && this.result?.maps?.ok;
            },
            get canSave() {
                return this.currentKey === '' || this.passed;
            },
            get isStale() {
                return this.status === 'done' && this.testedKey !== this.currentKey;
            },
            run() {
                const key = this.currentKey;

                if (! key) {
                    return;
                }

                this.cleanup();
                this.status = 'running';
                this.testedKey = key;
                this.result = null;

                // The iframe itself stays out of Alpine's reactive proxies, so its window compares as itself.
                const frame = document.createElement('iframe');

                const onMessage = (event) => {
                    if (event.origin !== window.location.origin || event.source !== frame.contentWindow) {
                        return;
                    }

                    if (event.data?.type === 'ontime-maps-check-ready') {
                        frame.contentWindow.postMessage({ type: 'ontime-maps-check', key }, window.location.origin);
                    }

                    if (event.data?.type === 'ontime-maps-check-result') {
                        this.result = event.data;
                        this.status = 'done';
                        window.removeEventListener('message', onMessage);

                        // The map stays as a preview when the key works.
                        if (! event.data.maps?.ok) {
                            this.cleanup();
                        }
                    }
                };

                window.addEventListener('message', onMessage);

                // Shown on the page: a browser does not render an iframe kept off screen, and Google only
                // checks the key once the map renders. It also lets the user see the map with their key.
                frame.src = this.checkUrl;
                frame.title = 'Peta tes Google Maps';
                frame.dataset.ontimeMapsCheck = '';
                frame.style.cssText = 'display:block;width:100%;height:260px;border:0;';
                this.$refs.preview.appendChild(frame);

                // A page that never answers still ends the test.
                setTimeout(() => {
                    if (this.status === 'running' && this.testedKey === key) {
                        this.result = { maps: { ok: false, message: 'Tes tidak selesai dalam 60 detik. Periksa koneksi internet lalu coba lagi.' }, places: null, geocoding: null };
                        this.status = 'done';
                        window.removeEventListener('message', onMessage);
                        this.cleanup();
                    }
                }, 60000);
            },
            cleanup() {
                document.querySelectorAll('iframe[data-ontime-maps-check]').forEach((frame) => frame.remove());
            },
        }"
    >
        <form wire:submit="save" class="space-y-6">
            {{ $this->form }}

            <div class="flex flex-wrap items-center gap-3">
                <x-filament::button
                    type="button"
                    color="gray"
                    icon="heroicon-o-signal"
                    x-on:click="run()"
                    x-bind:disabled="status === 'running' || currentKey === ''"
                >
                    <span x-text="status === 'running' ? 'Mengetes…' : 'Tes Koneksi'"></span>
                </x-filament::button>

                <x-filament::button type="submit" x-bind:disabled="! canSave" x-bind:class="{ 'opacity-50 cursor-not-allowed': ! canSave }">
                    Simpan
                </x-filament::button>

                <span class="text-sm text-gray-500 dark:text-gray-400">{{ $this->getGoogleMapsKeySource() }}</span>
            </div>

            <div
                x-ref="preview"
                x-show="status === 'running' || (passed && ! isStale)"
                x-cloak
                wire:ignore
                class="overflow-hidden rounded-lg border border-gray-200 dark:border-white/10"
            ></div>

            <p x-show="currentKey !== '' && ! passed && status !== 'running'" x-cloak class="text-sm text-gray-500 dark:text-gray-400">
                Tekan <strong>Tes Koneksi</strong> dulu; Simpan aktif setelah peta Google berhasil dimuat dengan key ini.
            </p>

            <p x-show="isStale" x-cloak class="text-sm text-warning-600 dark:text-warning-400">
                Key diubah setelah dites. Tes ulang sebelum menyimpan.
            </p>

            <div x-show="status === 'done' && ! isStale" x-cloak class="space-y-2 rounded-lg border border-gray-200 p-4 text-sm dark:border-white/10">
                <template x-for="item in [
                    { label: 'Peta (Maps JavaScript API)', value: result?.maps },
                    { label: 'Cari alamat (Places API New)', value: result?.places },
                    { label: 'Alamat terdeteksi (Geocoding API)', value: result?.geocoding },
                ]" :key="item.label">
                    <div class="flex items-start gap-2">
                        <span x-text="item.value === null ? '–' : (item.value.ok ? '✅' : '❌')"></span>
                        <div>
                            <span class="font-medium text-gray-950 dark:text-white" x-text="item.label"></span>
                            <span x-show="item.value === null" class="text-gray-500 dark:text-gray-400"> — tidak dites karena peta gagal.</span>
                            <span x-show="item.value && ! item.value.ok" class="text-danger-600 dark:text-danger-400" x-text="' — ' + (item.value?.message ?? '')"></span>
                            <span x-show="item.value?.ok" class="text-success-600 dark:text-success-400"> — berhasil.</span>
                        </div>
                    </div>
                </template>

                <p x-show="result?.maps?.ok && (! result?.places?.ok || ! result?.geocoding?.ok)" class="pt-1 text-gray-500 dark:text-gray-400">
                    Peta sudah bisa dipakai. Fitur yang gagal tetap jalan lewat OpenStreetMap sampai API-nya diaktifkan di Google Cloud Console.
                </p>
            </div>
        </form>
    </div>
</x-filament-panels::page>
