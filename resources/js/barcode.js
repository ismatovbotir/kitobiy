/**
 * Returns a BarcodeDetector for the given formats.
 *
 * Uses the browser's built-in detector when it reads all of them (Chrome on
 * Android). Elsewhere (iPhone Safari, Firefox, desktop) it lazy-loads the
 * zxing-wasm ponyfill, with the .wasm file served from our own build instead of a CDN.
 */
async function createDetector(formats) {
    if ('BarcodeDetector' in window) {
        const supported = await window.BarcodeDetector.getSupportedFormats().catch(() => []);

        if (formats.every((format) => supported.includes(format))) {
            return new window.BarcodeDetector({ formats });
        }
    }

    const [{ BarcodeDetector, prepareZXingModule }, { default: wasmUrl }] = await Promise.all([
        import('barcode-detector/ponyfill'),
        import('zxing-wasm/reader/zxing_reader.wasm?url'),
    ]);

    prepareZXingModule({
        overrides: {
            locateFile: (path, prefix) => (path.endsWith('.wasm') ? wasmUrl : prefix + path),
        },
    });

    return new BarcodeDetector({ formats });
}

/**
 * Reads EAN-13 (ISBN) barcodes on the back of a book.
 */
export function createIsbnDetector() {
    return createDetector(['ean_13']);
}

/**
 * Reads the QR code on a Kitobiy label.
 */
export function createQrDetector() {
    return createDetector(['qr_code']);
}

/**
 * Camera scanning only needs camera access; the detector itself is always available.
 */
export function canScanBarcodes() {
    return !! navigator.mediaDevices?.getUserMedia;
}
