{{-- Fixed Indonesian tax form: Lampiran SE-27/PJ.22/1986 (A4 Landscape, monochrome, locale-invariant). --}}
@php
    use App\Support\Pdf\EntertainmentNominativePdf;
    use App\Support\Pdf\FormDocument;

    $doc = EntertainmentNominativePdf::data($voucher, isset($branch) && is_string($branch) ? $branch : null);
    $fonts = $doc['fonts'];
    $letterhead = $doc['letterhead'];
    $cols = $doc['columns'];
    $editedGaWatermark = $doc['is_edited_by_ga'] ? FormDocument::editedGaWatermark() : null;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Daftar Nominatif Biaya Entertainment {{ $voucher->voucher_number }}</title>
    <style>
        @font-face { font-family: 'PO Noto Sans'; font-weight: normal; src: url('{{ $fonts['font_regular'] }}') format('truetype'); }
        @font-face { font-family: 'PO Noto Sans'; font-weight: bold; src: url('{{ $fonts['font_bold'] }}') format('truetype'); }

        body, div, table, td, th, p, h1, h2 { margin: 0; padding: 0; }
        @page { size: A4 landscape; margin: 8mm 9mm; }
        body { font-family: 'PO Noto Sans', sans-serif; font-size: 7.2pt; line-height: 3.1mm; color: #000; }

        .top-bar { width: 279mm; border-collapse: collapse; table-layout: fixed; }
        .top-bar td { border: 0; padding: 0; vertical-align: top; }
        .head-left { width: 73%; }
        .head-left img { display: block; width: 82mm; }
        .company-name { font-weight: bold; font-size: 10pt; line-height: 4.5mm; }
        .company-address { font-size: 7.5pt; line-height: 3.5mm; }
        .head-right { width: 27%; text-align: right; }

        .se-box { display: inline-block; width: 58mm; border: 0.6pt solid #000; padding: 1mm 1.8mm; text-align: left; font-size: 7pt; line-height: 3.05mm; }
        .se-voucher { margin-top: 0.8mm; padding-top: 0.6mm; border-top: 0.35pt solid #000; font-weight: bold; }

        .void-box { width: 279mm; border-collapse: collapse; margin-top: 1.5mm; margin-bottom: 1.2mm; }
        .void-box td { border: 1pt solid #000; padding: 1.2mm 2mm; }
        .void-title { font-weight: bold; font-size: 8.2pt; }
        .void-sub { font-size: 7.2pt; margin-top: 0.3mm; }

        .title-block { width: 279mm; text-align: center; margin-top: 0.5mm; margin-bottom: 1.8mm; }
        .title-main { font-size: 8.8pt; font-weight: bold; line-height: 3.8mm; letter-spacing: 0.12pt; }
        .title-sub { font-size: 8.3pt; font-weight: bold; line-height: 3.6mm; }
        .ga-watermark {
            position: fixed;
            top: 32mm;
            left: 44.5mm;
            width: 190mm;
            text-align: center;
            z-index: -1;
            pointer-events: none;
            user-select: none;
            -webkit-user-select: none;
        }
        .ga-watermark img {
            width: 190mm;
            height: auto;
            pointer-events: none;
            user-select: none;
            -webkit-user-select: none;
        }
        .ga-authorized-note {
            font-family: 'DejaVu Sans', Helvetica, sans-serif;
            font-style: italic;
            font-size: 7.2pt;
            line-height: 3.4mm;
            text-align: left;
            margin-top: 1mm;
            color: #000;
        }

        /* Automatic layout so DomPDF honors explicit mm widths on row-2 header cells and body cells instead of splitting colspans equally. */
        .nom-table { width: 279mm; border-collapse: collapse; }
        .nom-table thead { display: table-header-group; }
        .nom-table th {
            border: 0.5pt solid #000;
            font-weight: normal;
            text-align: center;
            vertical-align: middle;
            padding: 0.7mm 0.7mm;
            font-size: 7pt;
            line-height: 2.9mm;
        }
        .nom-table tbody td {
            border-left: 0.5pt solid #000;
            border-right: 0.5pt solid #000;
            border-top: 0;
            border-bottom: 0;
            padding: 0.25mm 0.7mm 0.2mm;
            vertical-align: top;
            font-size: 7.2pt;
            line-height: 3.05mm;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .nom-table tbody tr.event-first td { padding-top: 0.9mm; }
        .nom-table tbody tr.event-gap td { padding-top: 1.4mm; }
        .nom-table tbody tr.filler-row td { padding: 0; font-size: 1pt; line-height: 1pt; }
        .nom-table tr.total-row td {
            border: 0.5pt solid #000;
            padding: 1mm 0.9mm;
            font-weight: bold;
            font-size: 7.6pt;
            line-height: 3.4mm;
            vertical-align: middle;
        }

        .c-no { width: {{ $cols['no'] }}mm; }
        .c-date { width: {{ $cols['given_on'] }}mm; }
        .c-venue { width: {{ $cols['venue_name'] }}mm; }
        .c-addr { width: {{ $cols['venue_address'] }}mm; }
        .c-type { width: {{ $cols['type'] }}mm; }
        .c-amt { width: {{ $cols['amount'] }}mm; }
        .c-pax { width: {{ $cols['total_person'] }}mm; }
        .c-name { width: {{ $cols['relation_name'] }}mm; }
        .c-pos { width: {{ $cols['position'] }}mm; }
        .c-co { width: {{ $cols['company_name'] }}mm; }
        .c-biz { width: {{ $cols['business_type'] }}mm; }
        .c-sap { width: {{ $cols['sap_doc'] }}mm; }

        .center { text-align: center; }
        .right { text-align: right; }

        .signatures { width: 279mm; border-collapse: collapse; table-layout: fixed; margin-top: 3.5mm; page-break-inside: avoid; }
        .signatures td { border: 0; padding: 0; vertical-align: top; font-size: 7.8pt; line-height: 3.6mm; }
        .signatures td.sig-left { width: 50%; padding-left: 28mm; text-align: left; }
        .signatures td.sig-right { width: 50%; padding-right: 38mm; text-align: right; }
        .sig-space { height: 14mm; }
    </style>
</head>
<body>
    <table class="top-bar">
        <tr>
            <td class="head-left">
                @if($letterhead['header_image'])
                    <img src="{{ $letterhead['header_image'] }}" alt="{{ $letterhead['name'] }}">
                @else
                    <div class="company-name">{{ $letterhead['name'] }}</div>
                    <div class="company-address">{{ $letterhead['address'] }}</div>
                @endif
            </td>
            <td class="head-right">
                <div class="se-box">
                    <div>Lampiran Surat Edaran Dirjen Pajak</div>
                    <div>Nomor : SE-27/PJ.22/1986</div>
                    <div>Tgl 14 Juni 1986</div>
                    <div class="se-voucher">No. Voucher : {{ $voucher->voucher_number }}</div>
                </div>
            </td>
        </tr>
    </table>

    @if($voucher->isCancelled())
        <table class="void-box">
            <tr>
                <td>
                    <div class="void-title">VOID / CANCELLED</div>
                    <div class="void-sub">
                        Reason: {{ $voucher->void_reason ?: '-' }}
                        @if($voucher->voider)
                            ({{ $voucher->voider->name }} - {{ $doc['voided_at'] }})
                        @endif
                    </div>
                </td>
            </tr>
        </table>
    @endif

    <div class="title-block">
        <div class="title-main">DAFTAR NOMINATIF BIAYA ENTERTAINMENT DAN SEJENISNYA</div>
        <div class="title-sub">{{ $doc['tax_year'] !== '' ? 'TAHUN PAJAK '.$doc['tax_year'] : 'TAHUN PAJAK' }}</div>
    </div>

    @if($editedGaWatermark)
        <div class="ga-watermark"><img src="{{ $editedGaWatermark }}" alt=""></div>
    @endif

    <table class="nom-table">
        <thead>
            <tr>
                <th rowspan="2" class="c-no">No</th>
                <th colspan="4">Pemberian Entertainment dan Sejenisnya</th>
                <th colspan="6">Relasi Usaha yang diberikan Entertainment dan Sejenisnya</th>
                <th rowspan="2" class="c-sap">No.Document SAP (Diisi oleh Fin.Dept)</th>
            </tr>
            <tr>
                <th class="c-date">Tanggal</th>
                <th class="c-venue">Tempat</th>
                <th class="c-addr">Alamat</th>
                <th class="c-type">Jenis</th>
                <th class="c-amt">Jumlah (Rp)</th>
                <th class="c-pax">Total Person</th>
                <th class="c-name">Nama</th>
                <th class="c-pos">Posisi</th>
                <th class="c-co">Nama Perusahaan</th>
                <th class="c-biz">Jenis Usaha</th>
            </tr>
        </thead>
        <tbody>
            @forelse($doc['rows'] as $row)
                @php
                    $rowClass = $row['is_event_start']
                        ? ($row['is_first_event'] ? 'event-first' : 'event-gap')
                        : '';
                @endphp
                <tr @if($rowClass !== '') class="{{ $rowClass }}" @endif>
                    <td class="c-no center">{{ $row['no'] }}</td>
                    <td class="c-date center">{{ $row['given_on'] }}</td>
                    <td class="c-venue">{{ $row['venue_name'] }}</td>
                    <td class="c-addr">{{ $row['venue_address'] }}</td>
                    <td class="c-type">{{ $row['type'] }}</td>
                    <td class="c-amt right">{{ $row['amount'] }}</td>
                    <td class="c-pax center">{{ $row['total_person'] }}</td>
                    <td class="c-name">{{ $row['relation_name'] }}</td>
                    <td class="c-pos">{{ $row['position'] }}</td>
                    <td class="c-co">{{ $row['company_name'] }}</td>
                    <td class="c-biz">{{ $row['business_type'] }}</td>
                    <td class="c-sap">{{ $row['sap_doc'] }}</td>
                </tr>
            @empty
                <tr class="event-first">
                    <td class="c-no center">-</td>
                    <td class="c-date center">-</td>
                    <td class="c-venue">-</td>
                    <td class="c-addr">-</td>
                    <td class="c-type">-</td>
                    <td class="c-amt right">{{ $doc['total_formatted'] }}</td>
                    <td class="c-pax center">-</td>
                    <td class="c-name">-</td>
                    <td class="c-pos">-</td>
                    <td class="c-co">-</td>
                    <td class="c-biz">-</td>
                    <td class="c-sap"></td>
                </tr>
            @endforelse

            @if($doc['filler_height_mm'] > 0)
                <tr class="filler-row">
                    @foreach(['c-no', 'c-date', 'c-venue', 'c-addr', 'c-type', 'c-amt', 'c-pax', 'c-name', 'c-pos', 'c-co', 'c-biz', 'c-sap'] as $colClass)
                        <td class="{{ $colClass }}" style="height: {{ $doc['filler_height_mm'] }}mm">&nbsp;</td>
                    @endforeach
                </tr>
            @endif

            <tr class="total-row">
                <td colspan="5" class="center">TOTAL</td>
                <td class="right">{{ $doc['total_formatted'] }}</td>
                <td colspan="6"></td>
            </tr>
        </tbody>
    </table>

    @if($doc['is_edited_by_ga'])
        <div class="ga-authorized-note">Full Authorized by HRGA Dept. Head</div>
    @endif

    <table class="signatures">
        <tr>
            <td class="sig-left">
                <div>Mengetahui,</div>
                <div class="sig-space"></div>
            </td>
            <td class="sig-right">
                <div>Jakarta,</div>
                <div class="sig-space"></div>
            </td>
        </tr>
    </table>
</body>
</html>
