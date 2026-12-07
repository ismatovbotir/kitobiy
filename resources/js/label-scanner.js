import { canScanBarcodes, createQrDetector } from './barcode';

/** The same label still in view is ignored for this long. */
const REPEAT_IGNORED_MS = 4000;

/** A short pause after each read, so one label is not sent twice in a row. */
const PAUSE_AFTER_READ_MS = 1200;

/**
 * Keeps the camera on and sends every label QR code it reads to the Livewire
 * component's scan() method, so a whole shelf can be scanned in one go.
 */
export function labelScanner() {
    return {
        supported: canScanBarcodes(),
        scanning: false,
        failed: false,
        stream: null,
        lastValue: null,
        lastValueAt: 0,

        async start() {
            this.failed = false;
            this.scanning = true;

            try {
                this.stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
                this.$refs.video.srcObject = this.stream;
                await this.$refs.video.play();

                const detector = await createQrDetector();

                const tick = async () => {
                    if (! this.scanning) {
                        return;
                    }

                    const codes = await detector.detect(this.$refs.video).catch(() => []);
                    const value = codes.map((code) => code.rawValue).find((raw) => raw
                        && ! (raw === this.lastValue && Date.now() - this.lastValueAt < REPEAT_IGNORED_MS));

                    if (value) {
                        this.lastValue = value;
                        this.lastValueAt = Date.now();
                        navigator.vibrate?.(60);
                        await this.$wire.scan(value);
                        setTimeout(tick, PAUSE_AFTER_READ_MS);

                        return;
                    }

                    setTimeout(tick, 250);
                };

                tick();
            } catch (error) {
                this.stop();
                this.failed = true;
            }
        },

        stop() {
            this.scanning = false;
            this.stream?.getTracks().forEach((track) => track.stop());
            this.stream = null;
        },

        destroy() {
            this.stop();
        },
    };
}
