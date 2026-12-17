/*
 * Sorting products by price, size, price per kilo or litre, name or deals.
 * Picnic gives sizes as text ("6 x 330 ml", "1,5 liter", "8 = 16 rollen").
 */
(() => {
    const UNITS = { kilo: 1000, kg: 1000, gram: 1, gr: 1, g: 1, liter: 1000, l: 1000, dl: 100, cl: 10, ml: 1 };
    const WEIGHT = /(?:(\d+)\s*x\s*)?(\d+(?:\.\d+)?)\s*(kilo|kg|gram|gr|g|liter|l|dl|cl|ml)(?![a-z])/;
    const PIECES = /(?:(\d+)\s*x\s*)?(\d+(?:\.\d+)?)/;

    /** { amount, unit }: grams or millilitres ('kilo', 'liter'), or a number of pieces ('piece'); null when unknown. */
    function size(text) {
        const clean = (text ?? '').toLowerCase().replace(/(\d),(\d)/g, '$1.$2');
        const weight = clean.match(WEIGHT);
        if (weight) {
            const [, times, number, unit] = weight;
            // "1.000 gram" is a thousand grams, "1.125 kilo" is not a thousand kilos.
            const value = UNITS[unit] === 1 && /^\d\.\d{3}$/.test(number) ? number.replace('.', '') : number;
            const amount = Number(times ?? 1) * Number(value) * UNITS[unit];
            return amount > 0 ? { amount, unit: unit.startsWith('g') || unit.startsWith('k') ? 'kilo' : 'liter' } : null;
        }
        const pieces = clean.match(PIECES);
        const amount = pieces ? Number(pieces[1] ?? 1) * Number(pieces[2]) : 0;
        return amount > 0 ? { amount, unit: 'piece' } : null;
    }

    /** Cents per kilo, litre or piece, or null when the size is unknown. */
    function unitPrice(product) {
        const found = size(product.unit_quantity);
        return found && { cents: product.price_cents / (found.unit === 'piece' ? found.amount : found.amount / 1000), unit: found.unit };
    }

    // Grams and millilitres compare well enough; pieces do not, so those come after, and unknown sizes last.
    const rank = (found) => (!found ? 2 : found.unit === 'piece' ? 1 : 0);
    const measured = (measure, value, direction = 1) => (a, b) => {
        const [x, y] = [measure(a), measure(b)];
        return rank(x) - rank(y) || (x && y ? direction * (x[value] - y[value]) : 0);
    };
    const sizeOf = (product) => size(product.unit_quantity);
    const deal = (product) => Number(Boolean(product.promotion || product.original_price_cents));

    const ORDERS = {
        'price-up': (a, b) => a.price_cents - b.price_cents,
        'price-down': (a, b) => b.price_cents - a.price_cents,
        'size-down': measured(sizeOf, 'amount', -1),
        'size-up': measured(sizeOf, 'amount'),
        unit: measured(unitPrice, 'cents'),
        name: (a, b) => a.name.localeCompare(b.name, 'nl'),
        deals: (a, b) => deal(b) - deal(a),
    };

    window.unitPrice = unitPrice;
    /** A function to sort products with, or null for Picnic's own order. */
    window.productOrder = (key) => ORDERS[key] ?? null;
})();
