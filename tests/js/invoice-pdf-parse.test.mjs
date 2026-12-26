import test from 'node:test';
import assert from 'node:assert/strict';
import {
    digitsRequiredByTaxFileName,
    formatRupiah,
    numberRequiredByFileName,
    parseInvoicePdf,
    suggestFromDocuments,
    toCents,
} from '../../resources/js/invoice-pdf-parse.js';

// A line is a list of cells: 'text' (placed in 200pt wide columns) or [x, 'text'].
function page(...lines) {
    return lines.flatMap((cells, row) => cells.map((cell, column) => {
        const [x, str] = Array.isArray(cell) ? cell : [40 + column * 200, cell];
        return { str, x, y: 60 + row * 18, width: str.length * 5, height: 10 };
    }));
}

const parse = (...lines) => parseInvoicePdf([page(...lines)]);
const valueOf = (result, field) => result[field]?.value ?? null;

test('invoice number: labels, layouts and both languages', () => {
    const cases = [
        [[['Invoice No: INV-2026-001']], 'INV-2026-001'],
        [[['Invoice Number', 'INV.2026.001']], 'INV.2026.001'],
        [[['No. Invoice', ':', 'ADS/INV/09/001']], 'ADS/INV/09/001'],
        [[['Nomor Faktur Penjualan : FP-77']], 'FP-77'],
        [[['No Tagihan', 'TG 2026-12']], 'TG 2026-12'],
        [[['Invoice # 000123']], '000123'],
        [[['Invoice : INV-5']], 'INV-5'],
        // label above the value, column layout
        [[['Invoice No', 'Invoice Date'], ['INV-9', '12/05/2026']], 'INV-9'],
    ];
    for (const [lines, expected] of cases) {
        assert.equal(valueOf(parse(...lines), 'invoiceNumber'), expected, JSON.stringify(lines));
    }
});

test('a colon aligned in its own column joins the value and is not part of it', () => {
    const result = parse(
        [[40, 'No. Invoice'], [130, ':'], [140, 'INV-2026-0917']],
        [[40, 'Tanggal'], [130, ':'], [140, '17 September 2026']],
        [[40, 'No. PO'], [130, ':'], [140, '4500012345']],
        [[40, 'DPP'], [130, ': Rp 1.500.000']],
        [[40, 'PPN 11%'], [130, ':'], [140, 'Rp 165.000']],
        [[40, 'No. Faktur Pajak'], [130, ':'], [140, '010.000-26.12345678']],
    );
    assert.deepEqual(
        ['invoiceNumber', 'invoiceDate', 'dpp', 'vat', 'taxInvoiceNumber'].map((field) => valueOf(result, field)),
        ['INV-2026-0917', '2026-09-17', '1500000', '165000', '010.000-26.12345678'],
    );
});

test('invoice number: other documents numbers are never offered', () => {
    const result = parse(
        ['PO No: PO-2026-55', 'Delivery Note No: DN-77'],
        ['NPWP : 01.234.567.8-901.000', 'Phone: 021-5551234'],
        ['Bank Account No: 1234567890'],
        ['Invoice number must be quoted on payment'],
        ['Faktur Pajak No: 010.000-26.12345678'],
    );
    assert.equal(result.invoiceNumber, null);
});

test('invoice date: every supported format becomes Y-m-d', () => {
    const cases = [
        ['Invoice Date: 2026-05-12', '2026-05-12'],
        ['Invoice Date: 12/05/2026', '2026-05-12'],
        ['Invoice Date: 12-05-2026', '2026-05-12'],
        ['Invoice Date: 25.12.2026', '2026-12-25'],
        ['Tanggal Invoice : 12 Mei 2026', '2026-05-12'],
        ['Tanggal Invoice : 3 Agustus 2026', '2026-08-03'],
        ['Tgl. Invoice : 05-Des-2026', '2026-12-05'],
        ['Invoice Date May 12, 2026', '2026-05-12'],
        ['Invoice Date 1st October 2026', '2026-10-01'],
        ['Date: 31 Jan 2026', '2026-01-31'],
        ['Invoice Date / Tanggal : 12/05/2026', '2026-05-12'],
        // two readings in Indonesia: day first
        ['Tanggal : 03/04/2026', '2026-04-03'],
    ];
    for (const [text, expected] of cases) {
        assert.equal(valueOf(parse([text]), 'invoiceDate'), expected, text);
    }
});

test('invoice date: nothing when the format says otherwise or the date is impossible', () => {
    const cases = [
        ['Invoice Date (MM/DD/YYYY): 03/04/2026'],
        ['Invoice Date: 04/25/2026'],
        ['Invoice Date: 31/02/2026'],
        ['Invoice Date: 12/05/26'],
        ['Due Date: 12/05/2026'],
        ['PO Date: 12/05/2026'],
        ['Tanggal Jatuh Tempo : 12/05/2026'],
        ['Tanggal Kirim : 12/05/2026'],
        ['Tanggal Faktur Pajak : 12/05/2026'],
    ];
    for (const lines of cases) {
        assert.equal(parse(lines).invoiceDate, null, lines[0]);
    }
    // month-first evidence anywhere in the document blocks the ambiguous date
    assert.equal(parse(['Invoice Date: 03/04/2026'], ['Printed 04/25/2026']).invoiceDate, null);
});

test('invoice date: the specific label wins over a plain one, two different dates give nothing', () => {
    assert.equal(valueOf(parse(['Date: 01/02/2026'], ['Invoice Date: 12/05/2026']), 'invoiceDate'), '2026-05-12');
    assert.equal(parse(['Invoice Date: 12/05/2026'], ['Invoice Date: 13/05/2026']).invoiceDate, null);
});

test('DPP and VAT: Indonesian and English number formats stay strings', () => {
    const cases = [
        ['DPP : 1.234.567,89', '1234567.89'],
        ['DPP : 1,234,567.89', '1234567.89'],
        ['DPP Rp 1.234.567', '1234567'],
        ['DPP : 1.234.567,-', '1234567'],
        ['DPP: IDR 500.000', '500000'],
        ['DPP : 500.000,00', '500000'],
        ['DPP (Rp) : 500.000', '500000'],
        ['Dasar Pengenaan Pajak : 2.000.000', '2000000'],
        ['Tax Base IDR 1,000,000.50', '1000000.5'],
        ['DPP : 123456789012345.67', '123456789012345.67'],
    ];
    for (const [text, expected] of cases) {
        assert.equal(valueOf(parse([text]), 'dpp'), expected, text);
    }
    assert.equal(valueOf(parse(['PPN 11% : 135.802,47']), 'vat'), '135802.47');
    assert.equal(valueOf(parse(['VAT (11%)', 'Rp', '110.000']), 'vat'), '110000');
});

test('DPP: ambiguous, foreign or competing amounts are not suggested', () => {
    const cases = [
        ['DPP : 500.000'],
        ['DPP : 1,234'],
        ['DPP : 1,234.567'],
        ['DPP : 11%'],
        ['Grand Total : Rp 1.110.000'],
        ['Total : Rp 1.110.000'],
        ['DPP Nilai Lain : Rp 1.017.500'],
        ['DPP Nilai Lain (11/12 x Harga Jual)', 'Rp 1.017.500'],
        ['DPP', 'Nilai Lain', 'Rp 1.017.500'],
        ['DPP (11/12) : 1.017.500'],
        ['Harga belum termasuk PPN 1.000.000'],
    ];
    for (const lines of cases) {
        assert.equal(parse(lines).dpp, null, lines.join(' | '));
    }
    assert.equal(parse(['DPP : 1.000.000'], ['DPP : 2.000.000']).dpp, null);
    assert.equal(valueOf(parse(['DPP : 1.000.000'], ['DPP : 1.000.000,00']), 'dpp'), '1000000');
    const both = parse(['DPP : 1.110.000'], ['DPP Nilai Lain : 1.017.500']);
    assert.equal(valueOf(both, 'dpp'), '1110000');
});

test('a single separator is read as thousands only when the document shows its convention', () => {
    assert.equal(valueOf(parse(['Total : 1.110.000'], ['DPP : 500.000']), 'dpp'), '500000');
    assert.equal(parse(['Total : 1,110,000'], ['DPP : 500.000']).dpp, null);
    assert.equal(parse(['Total : 1.110.000'], ['Total : 1,110,000'], ['DPP : 500.000']).dpp, null);
});

test('DPP: summary block under a header row, but not a line-item column', () => {
    assert.equal(valueOf(parse(['DPP', 'PPN', 'Total'], ['1.000.000', '110.000', '1.110.000']), 'dpp'), '1000000');
    const items = parse(['Item', 'DPP'], ['Steel bar', '1.000.000'], ['Steel plate', '2.000.000']);
    assert.equal(items.dpp, null);
});

test('tax invoice number: Coretax 17 digits and e-Faktur 16 digits', () => {
    const cases = [
        [['Kode dan Nomor Seri Faktur Pajak: 04002600000000001'], '04.00.26.00000000001'],
        [['Kode dan Nomor Seri Faktur Pajak', '010.000-26.12345678'], '010.000-26.12345678'],
        [['No. Faktur Pajak : 0100002612345678'], '010.000-26.12345678'],
        [['Referensi 04.00.26.00000000002'], '04.00.26.00000000002'],
    ];
    for (const [lines, expected] of cases) {
        assert.equal(valueOf(parse(...lines.map(text => [text])), 'taxInvoiceNumber'), expected, lines.join(' '));
    }
    assert.equal(parse(['NPWP : 0123456789012345'], ['NIK 3171012345670001']).taxInvoiceNumber, null);
    assert.equal(parse(['No. Faktur Pajak : 12345']).taxInvoiceNumber, null);
});

test('two documents: DPP, number and date come from the invoice only; conflicts give nothing', () => {
    const invoice = [page(['Invoice No: INV-1'], ['DPP : 1.000.000'], ['PPN : 110.000'])];
    const tax = [page(
        ['Kode dan Nomor Seri Faktur Pajak: 04002600000000001'],
        ['Invoice No: OTHER-9'], ['Tanggal : 01/01/2026'], ['DPP : 9.999.999'], ['PPN : 110.000'],
    )];
    const merged = suggestFromDocuments({ invoice, tax });
    assert.equal(valueOf(merged, 'invoiceNumber'), 'INV-1');
    assert.equal(valueOf(merged, 'dpp'), '1000000');
    assert.equal(valueOf(merged, 'vat'), '110000');
    assert.equal(merged.invoiceDate, null);
    assert.equal(valueOf(merged, 'taxInvoiceNumber'), '04.00.26.00000000001');
    assert.equal(suggestFromDocuments({ tax }).dpp, null);

    const conflicting = suggestFromDocuments({ invoice, tax: [page(['PPN : Rp 120.000'])] });
    assert.equal(conflicting.vat, null);
});

test('pieces of one line drawn in any order and split into small items are rejoined', () => {
    const items = [
        { str: '001', x: 138, y: 100.6, width: 15, height: 10 },
        { str: 'No', x: 76, y: 100, width: 10, height: 10 },
        { str: 'Invoice', x: 40, y: 100.4, width: 33, height: 10 },
        { str: ':', x: 100, y: 99.8, width: 3, height: 10 },
        { str: 'INV-', x: 116, y: 100, width: 22, height: 10 },
    ];
    assert.equal(valueOf(parseInvoicePdf([items]), 'invoiceNumber'), 'INV-001');
});

test('hostile input stays fast and suggests nothing from noise', () => {
    const long = `Invoice No ${'1.'.repeat(200000)}`;
    const spaces = `DPP ${' '.repeat(200000)}x`;
    const many = Array.from({ length: 50000 }, (_, index) => ({ str: `DPP ${index}.000.000`, x: (index % 50) * 100, y: index, width: 60, height: 10 }));
    const started = Date.now();
    parseInvoicePdf([[{ str: long, x: 0, y: 0, width: 10, height: 10 }, { str: spaces, x: 0, y: 40, width: 10, height: 10 }]]);
    parseInvoicePdf([many, many, many]);
    assert.ok(Date.now() - started < 3000, `took ${Date.now() - started} ms`);
    assert.equal(parseInvoicePdf([[{ str: 'Invoice No: <img src=x onerror=1>', x: 0, y: 0, width: 10, height: 10 }]]).invoiceNumber, null);
    assert.deepEqual(Object.values(parseInvoicePdf([])), [null, null, null, null, null]);
    assert.deepEqual(Object.values(parseInvoicePdf([[{ str: null }, {}, null]])), [null, null, null, null, null]);
});

test('file name rule mirrors the server: extension, page and copy suffixes are ignored', () => {
    assert.equal(numberRequiredByFileName('INV-001.pdf'), 'INV-001');
    assert.equal(numberRequiredByFileName('INV-001_page2.PDF'), 'INV-001');
    assert.equal(numberRequiredByFileName('INV-001 (1).pdf'), 'INV-001');
    assert.equal(numberRequiredByFileName('invoice_3.pdf'), null);
    assert.equal(numberRequiredByFileName('.pdf'), null);
});

test('a plain date label is never read from underneath', () => {
    const table = parse(['Jakarta, 20 Mei 2026'], ['Tanggal', 'No. SJ', 'Jumlah'], ['02/05/2026', 'SJ-1', '1.000.000']);
    assert.equal(table.invoiceDate, null);
    assert.equal(parse(['Date'], ['02/05/2026']).invoiceDate, null);
    assert.equal(valueOf(parse(['Tanggal', '02/03/2026']), 'invoiceDate'), '2026-03-02');
});

test('a plain date label next to another document or a deadline is ignored', () => {
    const others = [
        'PO No: 55', 'Purchase Order 55', 'Surat Jalan: 8', 'No. SJ: 8', 'Delivery Order: 9', 'Delivery Note: 9',
        'DO No: 9', 'GR No: 7', 'Due Date: soon', 'Jatuh Tempo', 'Payment terms: 30 days', 'Pembayaran transfer',
    ];
    for (const other of others) {
        assert.equal(parse([other], ['Tanggal: 02/03/2026']).invoiceDate, null, `${other} above`);
        assert.equal(parse([other, 'Tanggal: 02/03/2026']).invoiceDate, null, `${other} on the same line`);
    }
    // Another block further up says nothing about this date.
    assert.equal(valueOf(parse(['PO No: 55'], [], [], ['Tanggal: 02/03/2026']), 'invoiceDate'), '2026-03-02');
});

test('a DPP that the VAT shows to be the 11/12 base is dropped', () => {
    const invoice = parse(['Harga Jual : 1.200.000'], ['DPP : 1.100.000'], ['PPN 12% : 132.000']);
    assert.equal(invoice.dpp, null);
    assert.equal(valueOf(invoice, 'vat'), '132000');
    assert.equal(parse(['DPP : 1.100.000'], ['PPN : 132.001']).dpp, null);
    assert.equal(valueOf(parse(['DPP : 1.200.000'], ['PPN : 132.000']), 'dpp'), '1200000');
    const split = suggestFromDocuments({ invoice: [page(['DPP : 1.100.000'])], tax: [page(['PPN : Rp 132.000'])] });
    assert.equal(split.dpp, null);
    assert.equal(valueOf(split, 'vat'), '132000');

    for (const lines of [
        [['DPP : 1.017.500'], ['(Nilai Lain)']],
        [['(Nilai Lain)'], ['DPP : 1.017.500']],
        [['DPP', '1.017.500'], ['(11/12 x Harga Jual)']],
    ]) {
        assert.equal(parse(...lines).dpp, null, JSON.stringify(lines));
    }
});

test('an invoice number with spaces is never cut short', () => {
    for (const number of ['INV 2026 001', '001/INV/PT ADS/V/2026', 'INV/2026/09 - 001', 'INV-2026 001']) {
        assert.equal(parse([`Invoice No: ${number}`]).invoiceNumber, null, number);
        assert.equal(parse(['Invoice No', number]).invoiceNumber, null, `${number} in its own cell`);
    }
    assert.equal(valueOf(parse(['Invoice No: INV-001 Original']), 'invoiceNumber'), 'INV-001');
});

test('a line-item column is recognised several rows further down', () => {
    for (const label of ['DPP', 'PPN']) {
        const result = parse(
            ['Item', label],
            ['Steel bar', '1.500.000'],
            ['length 20 x 30'],
            ['Steel plate', '2.500.000'],
            ['Total', '4.000.000'],
        );
        assert.equal(result[label === 'DPP' ? 'dpp' : 'vat'], null, label);
    }
});

test('amounts in another currency are not suggested', () => {
    const cases = [
        [['DPP (USD) : 1.000.000']],
        [['DPP USD 1.000.000']],
        [['DPP', 'US$ 1.000.000']],
        [['DPP', '1.000.000 EUR']],
        [['DPP : $1.000.000']],
        [['DPP (¥) : 1.000.000']],
        [['DPP (JPY)'], ['1.000.000']],
        [['DPP', 'USD', '1.000.000']],
        [['Tax Base CNY 1,000,000.50']],
        [['DPP RMB 1.000.000']],
        [['PPN : SGD 100.000']],
        [['VAT € 100.000']],
    ];
    for (const lines of cases) {
        const result = parse(...lines);
        assert.equal(result.dpp, null, JSON.stringify(lines));
        assert.equal(result.vat, null, JSON.stringify(lines));
    }
});

test('a text that is only partly a number gives no amount', () => {
    for (const text of [
        'DPP : Rp 1 000 000', 'DPP : Rp 1.000. 000', 'DPP : Rp 1,5 juta', 'DPP : Rp 1.500 ribu',
        'DPP : 1,5 juta', 'DPP 2026', 'Tax Base : 2026',
    ]) {
        assert.equal(parse([text]).dpp, null, text);
    }
    assert.equal(valueOf(parse(['DPP Rp 2026']), 'dpp'), '2026');
    assert.equal(valueOf(parse(['DPP : 15000']), 'dpp'), '15000');
    assert.equal(valueOf(parse(['DPP : Rp 1.000.000.']), 'dpp'), '1000000');
});

test('labels may start with "Jumlah"', () => {
    assert.equal(valueOf(parse(['Jumlah PPN (Pajak Pertambahan Nilai) : Rp 110.000']), 'vat'), '110000');
    assert.equal(valueOf(parse(['Jumlah DPP (Dasar Pengenaan Pajak)', '1.000.000']), 'dpp'), '1000000');
});

test('tax file name rule mirrors the server: its digits are the number, except the generic name', () => {
    assert.equal(digitsRequiredByTaxFileName('04.00.26.00000000001.pdf'), '04002600000000001');
    assert.equal(digitsRequiredByTaxFileName('FP 010.000-26.12345678.PDF'), '0100002612345678');
    // The server strips no page or copy suffix here, so the extra digit makes the name wrong.
    assert.equal(digitsRequiredByTaxFileName('04002600000000001 (1).pdf'), '040026000000000011');
    assert.equal(digitsRequiredByTaxFileName('scan.pdf'), '');
    assert.equal(digitsRequiredByTaxFileName('tax_invoice_3.pdf'), null);
});

test('amounts compare and print without floats', () => {
    assert.equal(toCents('1234567.89'), 123456789n);
    assert.equal(toCents('0'), 0n);
    assert.equal(toCents('12.5'), 1250n);
    assert.equal(toCents(''), null);
    assert.equal(toCents('1e5'), null);
    assert.equal(formatRupiah('123456789012345.67'), 'Rp 123.456.789.012.345,67');
    assert.equal(formatRupiah('1000000'), 'Rp 1.000.000');
});
