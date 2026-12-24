{{-- QR scanner: the camera of the device, a hand scanner (types + Enter) or typing. Calls $wire.{method}(code). --}}
<div wire:ignore x-data="expoScanner(@js($method))" x-on:livewire:navigating.window="stop()">
    <form x-on:submit.prevent="send(code)" class="flex gap-3">
        <div style="flex:1">
            <x-filament::input.wrapper>
                <x-filament::input type="search" x-model="code" x-ref="code" autofocus autocomplete="off" :placeholder="__('Scan the Premium Pass, or type the pass number / user ID / phone')" />
            </x-filament::input.wrapper>
        </div>
        <x-filament::button type="submit" icon="heroicon-m-check">{{ __('OK') }}</x-filament::button>
        <x-filament::button color="gray" icon="heroicon-m-camera" x-on:click="on ? stop() : start()"><span x-text="on ? @js(__('Stop')) : @js(__('Camera'))"></span></x-filament::button>
    </form>
    <p x-show="error" x-text="error" x-cloak class="mt-2 text-sm" style="color:#dc2626"></p>
    <video x-ref="video" x-show="on" x-cloak playsinline muted style="width:100%;max-height:320px;object-fit:cover;border-radius:.75rem;margin-top:1rem;background:#000"></video>
    <canvas x-ref="canvas" style="display:none"></canvas>
</div>
@once
<script src="{{ asset('js/jsqr.js') }}"></script>
<script>
    function expoScanner(method) {
        return {
            code: '', on: false, error: '', stream: null, last: '', lastAt: 0,
            send(code) {
                code = (code || '').trim();
                if (code) this.$wire.call(method, code);
                this.code = '';
                this.$refs.code.focus();
            },
            async start() {
                this.error = '';
                try {
                    this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
                } catch (e) {
                    this.error = @js(__('The camera could not be opened. Allow the camera for this site, or type the pass number.'));
                    return;
                }
                this.$refs.video.srcObject = this.stream;
                this.on = true;
                await this.$refs.video.play();
                this.tick();
            },
            stop() {
                this.on = false;
                if (this.stream) this.stream.getTracks().forEach(t => t.stop());
                this.stream = null;
            },
            destroy() { this.stop(); },
            tick() {
                if (!this.on) return;
                const v = this.$refs.video, c = this.$refs.canvas;
                if (v.videoWidth) {
                    const s = Math.min(1, 720 / v.videoWidth);
                    c.width = v.videoWidth * s; c.height = v.videoHeight * s;
                    const x = c.getContext('2d', { willReadFrequently: true });
                    x.drawImage(v, 0, 0, c.width, c.height);
                    const hit = jsQR(x.getImageData(0, 0, c.width, c.height).data, c.width, c.height, { inversionAttempts: 'dontInvert' });
                    // the same pass held in front of the camera is one scan
                    if (hit && hit.data) {
                        if (hit.data !== this.last || Date.now() - this.lastAt > 4000) this.send(hit.data);
                        this.last = hit.data; this.lastAt = Date.now();
                    }
                }
                setTimeout(() => this.tick(), 200);
            },
        };
    }
</script>
@endonce
