/*
 * Reads an EAN-13, UPC-A or EAN-8 barcode from a photo, without any library and
 * without a live camera (which browsers only allow over https).
 * window.readBarcode(file) => digits, or null when no barcode is found.
 */
(() => {
    'use strict';

    const LEFT = ['3211', '2221', '2122', '1411', '1132', '1231', '1114', '1312', '1213', '3112'].map((w) => [...w].map(Number));
    const MIRRORED = LEFT.map((w) => [...w].reverse());
    // Which of the first six digits are mirrored tells the 13th digit.
    const PARITY = ['000000', '001011', '001101', '001110', '010011', '011001', '011100', '010101', '010110', '011010'];
    const MAX_ERROR = 1.3; // summed over the four bars of a digit, in modules

    function validBarcode(digits) {
        if (!/^(\d{8}|\d{12,14})$/.test(digits)) return false;
        const sum = [...digits].reverse().reduce((all, digit, i) => all + Number(digit) * (i % 2 ? 3 : 1), 0);
        return sum % 10 === 0;
    }

    /** Widths of the dark and light stretches along one line; odd positions are dark. */
    function stretches(line, reach) {
        const n = line.length;
        const runs = [];
        let dark = false;
        let start = 0;
        let before = 0;
        for (let i = 0; i < n; i++) {
            let min = 255;
            let max = 0;
            for (let j = Math.max(0, i - reach), end = Math.min(n - 1, i + reach); j <= end; j++) {
                if (line[j] < min) min = line[j];
                if (line[j] > max) max = line[j];
            }
            const level = line[i] - (max - min < 30 ? 0 : (min + max) / 2);
            if ((level < 0) !== dark) {
                // Where between the two pixels the edge really is.
                const at = i === 0 ? 0 : i - 1 + Math.abs(before) / (Math.abs(before) + Math.abs(level) || 1);
                runs.push(at - start);
                start = at;
                dark = !dark;
            }
            before = level;
        }
        runs.push(n - start);
        return runs;
    }

    function digit(widths, sets) {
        let best = null;
        sets.forEach((patterns, set) => patterns.forEach((pattern, value) => {
            const error = pattern.reduce((sum, w, i) => sum + Math.abs(w - widths[i]), 0);
            if (!best || error < best.error) best = { error, value, set };
        }));
        return best.error <= MAX_ERROR ? best : null;
    }

    /** One code of `half` digits on each side, starting at the dark stretch `from`. */
    function readAt(runs, from, half) {
        const count = 11 + half * 8;
        const modules = 11 + half * 14;
        if (from + count > runs.length) return null;
        const part = runs.slice(from, from + count);
        const unit = part.reduce((a, b) => a + b, 0) / modules;
        const middle = 3 + half * 4;
        const guards = [0, 1, 2, middle, middle + 1, middle + 2, middle + 3, middle + 4, count - 3, count - 2, count - 1];
        if (guards.some((i) => part[i] < unit * 0.3 || part[i] > unit * 2)) return null;
        // White space is required on both sides.
        if (runs[from - 1] < unit * 3 || (runs[from + count] ?? 0) < unit * 3) return null;

        // Blur and ink make all dark bars a little too wide or too narrow.
        const mean = (wanted) => { const some = guards.filter((i) => i % 2 === wanted); return some.reduce((a, i) => a + part[i], 0) / some.length; };
        const extra = (mean(0) - mean(1)) / 2;
        const widths = part.map((w, i) => (i % 2 === 0 ? w - extra : w + extra) / unit);

        let digits = '';
        let parity = '';
        for (let i = 0; i < half * 2; i++) {
            const at = i < half ? 3 + i * 4 : 8 + i * 4;
            const found = digit(widths.slice(at, at + 4), i < half && half === 6 ? [LEFT, MIRRORED] : [LEFT]);
            if (!found) return null;
            digits += found.value;
            if (i < half) parity += found.set;
        }
        if (half === 6) {
            const first = PARITY.indexOf(parity);
            if (first < 0) return null;
            digits = first + digits;
        }
        return validBarcode(digits) ? digits : null;
    }

    function readLine(line, reach) {
        const runs = stretches(line, reach);
        for (const way of [runs, runs.length % 2 ? [...runs].reverse() : [0, ...runs].reverse()]) {
            for (let from = 1; from + 43 <= way.length; from += 2) {
                const digits = readAt(way, from, 6) || readAt(way, from, 4);
                if (digits) return digits;
            }
        }
        return null;
    }

    /** Lines across the photo in eight directions; two lines have to agree. */
    function scan(gray, width, height) {
        const votes = new Map();
        const size = Math.hypot(width, height);
        for (const degrees of [0, 90, 22.5, 157.5, 67.5, 112.5, 45, 135]) {
            const dx = Math.cos((degrees * Math.PI) / 180);
            const dy = Math.sin((degrees * Math.PI) / 180);
            for (let k = -24; k <= 24; k++) {
                const x0 = width / 2 - (dy * k * size) / 56;
                const y0 = height / 2 + (dx * k * size) / 56;
                const line = [];
                for (let t = -size / 2; t < size / 2; t++) {
                    const x = x0 + dx * t;
                    const y = y0 + dy * t;
                    const left = Math.floor(x);
                    const top = Math.floor(y);
                    if (left < 0 || top < 0 || left >= width - 1 || top >= height - 1) continue;
                    const at = top * width + left;
                    const fx = x - left;
                    const fy = y - top;
                    line.push((gray[at] * (1 - fx) + gray[at + 1] * fx) * (1 - fy) + (gray[at + width] * (1 - fx) + gray[at + width + 1] * fx) * fy);
                }
                if (line.length < 60) continue;
                for (const reach of [12, 40]) {
                    const digits = readLine(line, reach);
                    if (!digits) continue;
                    votes.set(digits, (votes.get(digits) || 0) + 1);
                    if (votes.get(digits) >= 2) return digits;
                    break;
                }
            }
        }
        return null;
    }

    async function readBarcode(file) {
        const url = URL.createObjectURL(file);
        try {
            const img = new Image();
            img.src = url;
            await img.decode();
            // Small first: that is fast and evens out noise. Larger when the code is far away.
            for (const most of [900, 1800]) {
                const scale = Math.min(1, most / Math.max(img.naturalWidth, img.naturalHeight));
                const canvas = document.createElement('canvas');
                canvas.width = Math.round(img.naturalWidth * scale);
                canvas.height = Math.round(img.naturalHeight * scale);
                const context = canvas.getContext('2d', { willReadFrequently: true });
                context.drawImage(img, 0, 0, canvas.width, canvas.height);
                const { data } = context.getImageData(0, 0, canvas.width, canvas.height);
                const gray = new Uint8ClampedArray(data.length / 4);
                for (let i = 0; i < gray.length; i++) gray[i] = data[i * 4] * 0.3 + data[i * 4 + 1] * 0.59 + data[i * 4 + 2] * 0.11;
                const digits = scan(gray, canvas.width, canvas.height);
                if (digits) return digits;
                if (scale === 1) break;
            }
            return null;
        } finally {
            URL.revokeObjectURL(url);
        }
    }

    window.readBarcode = readBarcode;
    window.validBarcode = validBarcode;
})();
