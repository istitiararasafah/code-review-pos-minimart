/**
 * Shared Indonesian Rupiah (IDR) formatting and parsing helpers.
 */
(function (global) {
    function round2(amount) {
        return Math.round((Number(amount) + Number.EPSILON) * 100) / 100;
    }

    function formatIDR(amount) {
        const num = Number(amount);
        if (!Number.isFinite(num)) {
            return 'Rp 0';
        }
        return 'Rp ' + new Intl.NumberFormat('id-ID', {
            minimumFractionDigits: 0,
            maximumFractionDigits: 2
        }).format(num);
    }

    function parseIDR(value) {
        if (typeof value === 'number') {
            return Number.isFinite(value) ? value : 0;
        }
        if (typeof value !== 'string') {
            return 0;
        }
        const trimmed = value.trim();
        if (trimmed === '') {
            return 0;
        }
        // Standard numeric / DB decimal string like "700000.00" or "12500.5"
        if (/^-?\d+(\.\d{1,2})?$/.test(trimmed)) {
            return parseFloat(trimmed) || 0;
        }
        let cleaned = trimmed.replace(/^\s*rp\.?\s*/i, '').replace(/\s+/g, '');
        if (/^-?\d{1,3}(\.\d{3})+(,\d+)?$/.test(cleaned)) {
            cleaned = cleaned.replace(/\./g, '').replace(',', '.');
        } else {
            cleaned = cleaned.replace(/\./g, '').replace(',', '.');
        }
        const parsed = parseFloat(cleaned);
        return Number.isFinite(parsed) ? parsed : 0;
    }

    function formatIDRInputElement(input) {
        if (!input) {
            return;
        }
        const rawDigits = String(input.value || '').replace(/[^\d]/g, '');
        if (rawDigits === '') {
            input.value = '';
            return;
        }
        input.value = formatIDR(parseInt(rawDigits, 10));
    }

    function setIDRInputValue(input, numericValue) {
        if (!input) {
            return;
        }
        const num = parseIDR(numericValue);
        input.value = formatIDR(Math.max(0, Math.round(num)));
    }

    function attachIDRInput(input, onChangeCallback) {
        if (!input || input.dataset.idrBound === '1') {
            return;
        }
        input.dataset.idrBound = '1';
        if (input.value !== '') {
            setIDRInputValue(input, input.value);
        }
        input.addEventListener('input', function () {
            formatIDRInputElement(input);
            if (typeof onChangeCallback === 'function') {
                onChangeCallback(input);
            }
        });
        input.addEventListener('blur', function () {
            if (input.value !== '') {
                formatIDRInputElement(input);
            }
            if (typeof onChangeCallback === 'function') {
                onChangeCallback(input);
            }
        });
    }

    global.round2 = round2;
    global.formatIDR = formatIDR;
    global.parseIDR = parseIDR;
    global.formatIDRInputElement = formatIDRInputElement;
    global.setIDRInputValue = setIDRInputValue;
    global.attachIDRInput = attachIDRInput;
})(window);
