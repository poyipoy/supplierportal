{{-- Fixed Indonesian UPD claim form (A4 Landscape, monochrome, locale-invariant) matching reference sheet. --}}
@php
    use App\Support\Pdf\UpdClaimPdf;

    $doc = UpdClaimPdf::data($voucher, isset($branch) && is_string($branch) ? $branch : null);
    $fonts = $doc['fonts'];
    $cols = $doc['columns'];
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Perjalanan Dinas Dalam / Luar Kota {{ $voucher->voucher_number }}</title>
    <style>
        @font-face { font-family: 'PO Noto Sans'; font-weight: normal; src: url('{{ $fonts['font_regular'] }}') format('truetype'); }
        @font-face { font-family: 'PO Noto Sans'; font-weight: bold; src: url('{{ $fonts['font_bold'] }}') format('truetype'); }

        *, *::before, *::after { box-sizing: border-box; }
        body, div, table, td, th, p, h1, h2 { margin: 0; padding: 0; }
        @page { size: A4 landscape; margin: 7mm 9mm; }
        body { font-family: 'PO Noto Sans', sans-serif; font-size: 7.1pt; line-height: 3.15mm; color: #000; }

        .header-block { width: 279mm; border-collapse: collapse; margin-bottom: 1.5mm; border-bottom: 0.6pt solid #000; }
        .header-block td { border: 0; padding: 0 0 1.2mm 0; vertical-align: middle; }
        .head-logo { width: 43mm; text-align: left; }
        .head-logo img { display: block; width: 39mm; height: auto; }
        .head-meta { text-align: left; padding-left: 3.5mm !important; }
        .doc-heading { font-size: 8.6pt; font-weight: bold; line-height: 3.7mm; letter-spacing: 0.15pt; }
        .doc-company { font-size: 8.1pt; font-weight: bold; line-height: 3.5mm; }
        .period-row { width: 108mm; border-collapse: collapse; margin-top: 0.4mm; }
        .period-row td { border: 0; padding: 0; font-size: 7.4pt; line-height: 3.2mm; }
        .period-label { width: 21mm; }
        .period-value { width: 52mm; text-align: center; font-weight: normal; }
        .period-hint { width: 35mm; text-align: left; }

        .void-box { width: 279mm; border-collapse: collapse; margin-top: 0.8mm; margin-bottom: 1.2mm; }
        .void-box td { border: 1pt solid #000; padding: 1mm 1.8mm; }
        .void-title { font-weight: bold; font-size: 8pt; }
        .void-sub { font-size: 7pt; margin-top: 0.25mm; }

        .ga-watermark {
            position: fixed;
            top: 28mm;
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
            font-size: 7.1pt;
            line-height: 3.2mm;
            text-align: left;
            margin-top: 0.8mm;
            color: #000;
        }

        /* Automatic layout with border-box honors explicit mm leaf widths without colspan drift or right-edge padding overflow. */
        .upd-table { width: 279mm; border-collapse: collapse; }
        .upd-table thead { display: table-header-group; }
        .upd-table th {
            border: 0.6pt solid #000;
            font-weight: normal;
            text-align: center;
            vertical-align: middle;
            padding: 0.45mm 0.45mm;
            font-size: 6.7pt;
            line-height: 2.65mm;
        }
        .upd-table tbody td {
            border-left: 0.6pt solid #000;
            border-right: 0.6pt solid #000;
            border-top: 0;
            border-bottom: 0;
            padding: 0.32mm 0.5mm;
            vertical-align: top;
            font-size: 7.0pt;
            line-height: 3.1mm;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .upd-table tbody tr.first-row td { padding-top: 0.85mm; }
        .upd-table tbody tr.filler-row td { padding: 0; font-size: 1pt; line-height: 1pt; }
        .upd-table tr.total-row td {
            border: 0.6pt solid #000;
            padding: 0.7mm 0.5mm;
            font-size: 7.1pt;
            line-height: 3.1mm;
            vertical-align: middle;
        }
        .upd-table tr.total-row td.shaded {
            background-color: #c8c8c8;
        }

        body.density-compact .upd-table th { padding: 0.4mm 0.45mm; font-size: 6.4pt; line-height: 2.4mm; }
        body.density-compact .upd-table tbody td { padding: 0.22mm 0.55mm; font-size: 6.2pt; line-height: 2.55mm; }
        body.density-compact .upd-table tbody tr.first-row td { padding-top: 0.55mm; }
        body.density-compact .upd-table tr.total-row td { padding: 0.55mm 0.6mm; font-size: 6.6pt; line-height: 2.6mm; }
        body.density-compact .sig-space { height: 9mm; }

        body.density-ultra .upd-table th { padding: 0.3mm 0.35mm; font-size: 5.9pt; line-height: 2.15mm; }
        body.density-ultra .upd-table tbody td { padding: 0.14mm 0.45mm; font-size: 5.5pt; line-height: 2.15mm; }
        body.density-ultra .upd-table tbody tr.first-row td { padding-top: 0.35mm; }
        body.density-ultra .upd-table tr.total-row td { padding: 0.4mm 0.5mm; font-size: 6.0pt; line-height: 2.25mm; }
        body.density-ultra .footer-wrap { margin-top: 1.5mm; }
        body.density-ultra .sig-space { height: 7mm; }

        .c-tgl { width: {{ $cols['tgl'] }}mm; }
        .c-claim { width: {{ $cols['claim'] }}mm; }
        .c-tujuan { width: {{ $cols['tujuan'] }}mm; }
        .c-ene { width: {{ $cols['ene'] }}mm; }
        .c-km-before { width: {{ $cols['km_before'] }}mm; }
        .c-km-after { width: {{ $cols['km_after'] }}mm; }
        .c-km-net { width: {{ $cols['km_net'] }}mm; }
        .c-km-comp { width: {{ $cols['km_net_computed'] }}mm; }
        .c-amt { width: {{ $cols['amount'] }}mm; }
        .km-legacy { font-size: 6.2pt; line-height: 2.7mm; color: #333; margin-top: 0.3mm; }
        .c-arp { width: {{ $cols['atasan_rp'] }}mm; }
        .c-apf { width: {{ $cols['atasan_paraf'] }}mm; }
        .c-hrp { width: {{ $cols['hrga_rp'] }}mm; }
        .c-hpf { width: {{ $cols['hrga_paraf'] }}mm; }
        .c-drp { width: {{ $cols['direksi_rp'] }}mm; }
        .c-dpf { width: {{ $cols['direksi_paraf'] }}mm; }
        .c-pol { width: {{ $cols['policy'] }}mm; }

        .center { text-align: center; }
        .right { text-align: right; }

        .amt-row { position: relative; display: block; width: 100%; white-space: nowrap; }
        .amt-curr { position: absolute; left: 0; top: 0; }
        .amt-num { display: block; text-align: right; }

        .footer-wrap { width: 279mm; border-collapse: collapse; table-layout: fixed; margin-top: 2mm; page-break-inside: avoid; }
        .footer-wrap td { border: 0; padding: 0; vertical-align: top; font-size: 7.6pt; line-height: 3.5mm; }
        .footer-left { width: 92mm; }
        .footer-total { width: 55mm; padding-top: 3.5mm !important; white-space: nowrap; text-align: left; }
        .footer-spacer { width: 132mm; }

        .sig-label { margin-top: 1mm; padding-left: 3mm; }
        .sig-space { height: 12mm; }
        .sig-meta { border-collapse: collapse; }
        .sig-meta td { border: 0; padding: 0; font-size: 7.6pt; line-height: 3.6mm; }
        .sig-meta-lbl { width: 12mm; }
        .sig-meta-sep { width: 3mm; }
    </style>
</head>
<body class="density-{{ $doc['density'] }}">
    <table class="header-block">
        <tr>
            @if($doc['logo_image'])
                <td class="head-logo">
                    <img src="{{ $doc['logo_image'] }}" alt="{{ $doc['company_name'] }}">
                </td>
            @endif
            <td class="head-meta">
                <div class="doc-heading">PERJALANAN DINAS DALAM / LUAR KOTA</div>
                <div class="doc-company">{{ $doc['company_name'] }}</div>
                <table class="period-row">
                    <tr>
                        <td class="period-label">PERIODE :</td>
                        <td class="period-value">{{ $doc['period_label'] }}</td>
                        <td class="period-hint">(bln&amp;th)</td>
                    </tr>
                </table>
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

    @if($doc['is_edited_by_ga'] && ($editedGaWatermark = \App\Support\Pdf\FormDocument::editedGaWatermark()))
        <div class="ga-watermark"><img src="{{ $editedGaWatermark }}" alt=""></div>
    @endif

    <table class="upd-table">
        <colgroup>
            <col class="c-tgl">
            <col class="c-claim">
            <col class="c-tujuan">
            <col class="c-ene">
            <col class="c-km-before">
            <col class="c-km-after">
            <col class="c-km-net">
            <col class="c-km-comp">
            <col class="c-amt">
            <col class="c-arp">
            <col class="c-apf">
            <col class="c-hrp">
            <col class="c-hpf">
            <col class="c-drp">
            <col class="c-dpf">
            <col class="c-pol">
        </colgroup>
        <thead>
            <tr>
                <th rowspan="3" class="c-tgl">TGL</th>
                <th colspan="2">URAIAN</th>
                <th rowspan="3" class="c-ene">E/NE</th>
                <th rowspan="3" class="c-km-before">KM<br>Before</th>
                <th rowspan="3" class="c-km-after">KM<br>After</th>
                <th rowspan="3" class="c-km-net">KM<br>Net</th>
                <th rowspan="3" class="c-km-comp">KM Net<br>Terhitung</th>
                <th rowspan="3" class="c-amt">JML CLAIM<br>(Rp)</th>
                <th colspan="6">PERSETUJUAN</th>
                <th rowspan="3" class="c-pol">KETERANGAN &nbsp; POLICY</th>
            </tr>
            <tr>
                <th rowspan="2" class="c-claim">CLAIM</th>
                <th rowspan="2" class="c-tujuan">TUJUAN</th>
                <th colspan="2">ATASAN</th>
                <th colspan="2">HRGA</th>
                <th colspan="2">DIREKSI</th>
            </tr>
            <tr>
                <th class="c-arp">(Rp)</th>
                <th class="c-apf">(Paraf)</th>
                <th class="c-hrp">(Rp)</th>
                <th class="c-hpf">(Paraf)</th>
                <th class="c-drp">(Rp)</th>
                <th class="c-dpf">(Paraf)</th>
            </tr>
        </thead>
        <tbody>
            @forelse($doc['rows'] as $rowIndex => $row)
                <tr @if($rowIndex === 0) class="first-row" @endif>
                    <td class="c-tgl center">{{ $row['tgl'] }}</td>
                    <td class="c-claim">
                        {{ $row['claim'] }}
                        @if($row['km60_legacy'] !== '')
                            <div class="km-legacy">KM &gt; 60 (lama): {{ $row['km60_legacy'] }}</div>
                        @endif
                    </td>
                    <td class="c-tujuan">{{ $row['tujuan'] }}</td>
                    <td class="c-ene center">{{ $row['ene'] }}</td>
                    <td class="c-km-before right">{{ $row['km_before'] }}</td>
                    <td class="c-km-after right">{{ $row['km_after'] }}</td>
                    <td class="c-km-net right">{{ $row['km_net'] }}</td>
                    <td class="c-km-comp right">{{ $row['km_net_computed'] }}</td>
                    <td class="c-amt">
                        <div class="amt-row">
                            <span class="amt-curr">Rp</span>
                            <span class="amt-num">{{ $row['amount'] }}</span>
                        </div>
                    </td>
                    <td class="c-arp"></td>
                    <td class="c-apf"></td>
                    <td class="c-hrp"></td>
                    <td class="c-hpf"></td>
                    <td class="c-drp"></td>
                    <td class="c-dpf"></td>
                    <td class="c-pol"></td>
                </tr>
            @empty
                <tr class="first-row">
                    <td class="c-tgl center">-</td>
                    <td class="c-claim">-</td>
                    <td class="c-tujuan"></td>
                    <td class="c-ene center">-</td>
                    <td class="c-km-before"></td>
                    <td class="c-km-after"></td>
                    <td class="c-km-net"></td>
                    <td class="c-km-comp"></td>
                    <td class="c-amt">
                        <div class="amt-row">
                            <span class="amt-curr">Rp</span>
                            <span class="amt-num">{{ $doc['total_formatted'] }}</span>
                        </div>
                    </td>
                    <td class="c-arp"></td>
                    <td class="c-apf"></td>
                    <td class="c-hrp"></td>
                    <td class="c-hpf"></td>
                    <td class="c-drp"></td>
                    <td class="c-dpf"></td>
                    <td class="c-pol"></td>
                </tr>
            @endforelse

            @if($doc['filler_height_mm'] > 0)
                <tr class="filler-row">
                    @foreach(['c-tgl', 'c-claim', 'c-tujuan', 'c-ene', 'c-km-before', 'c-km-after', 'c-km-net', 'c-km-comp', 'c-amt', 'c-arp', 'c-apf', 'c-hrp', 'c-hpf', 'c-drp', 'c-dpf', 'c-pol'] as $colClass)
                        <td class="{{ $colClass }}" style="height: {{ $doc['filler_height_mm'] }}mm">&nbsp;</td>
                    @endforeach
                </tr>
            @endif

            <tr class="total-row">
                <td colspan="8" class="center">TOTAL &nbsp;=</td>
                <td class="c-amt">
                    <div class="amt-row">
                        <span class="amt-curr">Rp</span>
                        <span class="amt-num">{{ $doc['total_formatted'] }}</span>
                    </div>
                </td>
                <td class="c-arp"></td>
                <td class="c-apf shaded"></td>
                <td class="c-hrp"></td>
                <td class="c-hpf shaded"></td>
                <td class="c-drp"></td>
                <td class="c-dpf shaded"></td>
                <td class="c-pol shaded"></td>
            </tr>
        </tbody>
    </table>

    @if($doc['is_edited_by_ga'])
        <div class="ga-authorized-note">Full Authorized by HRGA Dept. Head</div>
    @endif

    <table class="footer-wrap">
        <tr>
            <td class="footer-left">
                <div>{{ $doc['footer_city_date'] }}</div>
                <div class="sig-label">Pemohon</div>
                <div class="sig-space"></div>
                <table class="sig-meta">
                    <tr>
                        <td class="sig-meta-lbl">Nama</td>
                        <td class="sig-meta-sep">:</td>
                        <td>{{ $doc['applicant_name'] }}</td>
                    </tr>
                    <tr>
                        <td class="sig-meta-lbl">NPK</td>
                        <td class="sig-meta-sep">:</td>
                        <td>{{ $doc['applicant_npk'] }}</td>
                    </tr>
                </table>
            </td>
            <td class="footer-total">TOTAL : &nbsp; <strong>Rp {{ $doc['total_formatted'] }}</strong></td>
            <td class="footer-spacer"></td>
        </tr>
    </table>
</body>
</html>

