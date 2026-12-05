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

        body, div, table, td, th, p, h1, h2 { margin: 0; padding: 0; }
        @page { size: A4 landscape; margin: 8mm 9mm; }
        body { font-family: 'PO Noto Sans', sans-serif; font-size: 7.4pt; line-height: 3.4mm; color: #000; }

        .header-block { width: 279mm; border-collapse: collapse; margin-bottom: 1.2mm; }
        .header-block td { border: 0; padding: 0; vertical-align: bottom; }
        .doc-heading { font-size: 8.6pt; font-weight: bold; line-height: 4mm; letter-spacing: 0.15pt; }
        .doc-company { font-size: 8.4pt; font-weight: bold; line-height: 3.9mm; }
        .period-row { width: 112mm; border-collapse: collapse; margin-top: 0.8mm; }
        .period-row td { border: 0; padding: 0; font-size: 7.6pt; line-height: 3.5mm; }
        .period-label { width: 24mm; }
        .period-value { width: 58mm; text-align: center; font-weight: normal; }
        .period-hint { width: 30mm; text-align: left; }

        .void-box { width: 279mm; border-collapse: collapse; margin-top: 1.2mm; margin-bottom: 1.5mm; }
        .void-box td { border: 1pt solid #000; padding: 1.2mm 2mm; }
        .void-title { font-weight: bold; font-size: 8.2pt; }
        .void-sub { font-size: 7.2pt; margin-top: 0.3mm; }

        .ga-edited-note {
            font-family: 'DejaVu Sans', Helvetica, sans-serif;
            font-style: italic;
            font-size: 7.5pt;
            line-height: 3.4mm;
            text-align: left;
            margin-top: 0.6mm;
            margin-bottom: 0.9mm;
            color: #000;
        }

        .upd-table { width: 279mm; border-collapse: collapse; table-layout: fixed; }
        .upd-table thead { display: table-header-group; }
        .upd-table th {
            border: 0.6pt solid #000;
            font-weight: normal;
            text-align: center;
            vertical-align: middle;
            padding: 0.6mm 0.7mm;
            font-size: 7.1pt;
            line-height: 2.9mm;
        }
        .upd-table tbody td {
            border-left: 0.6pt solid #000;
            border-right: 0.6pt solid #000;
            border-top: 0;
            border-bottom: 0;
            padding: 0.35mm 1mm;
            vertical-align: top;
            font-size: 7.4pt;
            line-height: 3.4mm;
            word-wrap: break-word;
            overflow-wrap: break-word;
        }
        .upd-table tbody tr.first-row td { padding-top: 1.1mm; }
        .upd-table tbody tr.filler-row td { padding: 0; font-size: 1pt; line-height: 1pt; }
        .upd-table tr.total-row td {
            border: 0.6pt solid #000;
            padding: 0.9mm 1mm;
            font-size: 7.5pt;
            line-height: 3.4mm;
            vertical-align: middle;
        }
        .upd-table tr.total-row td.shaded {
            background-color: #c8c8c8;
        }

        .c-tgl { width: {{ $cols['tgl'] }}mm; }
        .c-claim { width: {{ $cols['claim'] }}mm; }
        .c-tujuan { width: {{ $cols['tujuan'] }}mm; }
        .c-ene { width: {{ $cols['ene'] }}mm; }
        .c-km { width: {{ $cols['km60'] }}mm; }
        .c-amt { width: {{ $cols['amount'] }}mm; }
        .c-arp { width: {{ $cols['atasan_rp'] }}mm; }
        .c-apf { width: {{ $cols['atasan_paraf'] }}mm; }
        .c-hrp { width: {{ $cols['hrga_rp'] }}mm; }
        .c-hpf { width: {{ $cols['hrga_paraf'] }}mm; }
        .c-drp { width: {{ $cols['direksi_rp'] }}mm; }
        .c-dpf { width: {{ $cols['direksi_paraf'] }}mm; }
        .c-pol { width: {{ $cols['policy'] }}mm; }

        .center { text-align: center; }
        .right { text-align: right; }

        .amt-inner { width: 100%; border-collapse: collapse; }
        .amt-inner td { border: 0 !important; padding: 0 !important; line-height: 3.4mm; font-size: 7.4pt; }
        .amt-curr { width: 5.5mm; text-align: left; }
        .amt-num { text-align: right; }

        .footer-wrap { width: 279mm; border-collapse: collapse; table-layout: fixed; margin-top: 2.5mm; page-break-inside: avoid; }
        .footer-wrap td { border: 0; padding: 0; vertical-align: top; font-size: 7.8pt; line-height: 3.8mm; }
        .footer-left { width: 103mm; }
        .footer-total-label { width: 14mm; padding-top: 3.8mm !important; text-align: left; }
        .footer-total-val { width: 23mm; padding-top: 3.8mm !important; font-weight: bold; }
        .footer-spacer { width: 139mm; }

        .sig-label { margin-top: 1.5mm; padding-left: 3mm; }
        .sig-space { height: 15mm; }
        .sig-meta { border-collapse: collapse; }
        .sig-meta td { border: 0; padding: 0; font-size: 7.8pt; line-height: 3.9mm; }
        .sig-meta-lbl { width: 12mm; }
        .sig-meta-sep { width: 3mm; }
    </style>
</head>
<body>
    <table class="header-block">
        <tr>
            <td>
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

    @if($doc['is_edited_by_ga'])
        <div class="ga-edited-note">edited by GA</div>
    @endif

    <table class="upd-table">
        <thead>
            <tr>
                <th rowspan="3" class="c-tgl">TGL</th>
                <th colspan="2">URAIAN</th>
                <th rowspan="3" class="c-ene">E/NE</th>
                <th rowspan="3" class="c-km">KM<br>&gt;60</th>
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
                    <td class="c-claim">{{ $row['claim'] }}</td>
                    <td class="c-tujuan">{{ $row['tujuan'] }}</td>
                    <td class="c-ene center">{{ $row['ene'] }}</td>
                    <td class="c-km center">{{ $row['km60'] }}</td>
                    <td class="c-amt">
                        <table class="amt-inner">
                            <tr>
                                <td class="amt-curr">Rp</td>
                                <td class="amt-num">{{ $row['amount'] }}</td>
                            </tr>
                        </table>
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
                    <td class="c-km"></td>
                    <td class="c-amt">
                        <table class="amt-inner">
                            <tr>
                                <td class="amt-curr">Rp</td>
                                <td class="amt-num">{{ $doc['total_formatted'] }}</td>
                            </tr>
                        </table>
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
                    @foreach(['c-tgl', 'c-claim', 'c-tujuan', 'c-ene', 'c-km', 'c-amt', 'c-arp', 'c-apf', 'c-hrp', 'c-hpf', 'c-drp', 'c-dpf', 'c-pol'] as $colClass)
                        <td class="{{ $colClass }}" style="height: {{ $doc['filler_height_mm'] }}mm">&nbsp;</td>
                    @endforeach
                </tr>
            @endif

            <tr class="total-row">
                <td colspan="5" class="center">TOTAL &nbsp;=</td>
                <td class="c-amt">
                    <table class="amt-inner">
                        <tr>
                            <td class="amt-curr">Rp</td>
                            <td class="amt-num">{{ $doc['total_formatted'] }}</td>
                        </tr>
                    </table>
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
            <td class="footer-total-label">TOTAL :</td>
            <td class="footer-total-val">
                <table class="amt-inner">
                    <tr>
                        <td class="amt-curr" style="font-weight: bold">Rp</td>
                        <td class="amt-num" style="font-weight: bold">{{ $doc['total_formatted'] }}</td>
                    </tr>
                </table>
            </td>
            <td class="footer-spacer"></td>
        </tr>
    </table>
</body>
</html>

