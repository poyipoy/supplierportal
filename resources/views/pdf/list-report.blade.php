{{--
    Grid list report printed from the Infor-style print dialog. Monochrome like the other ADASI print
    forms (pdf/layout.blade.php); its own file because paper and orientation are chosen by the user.
    Column labels and cells arrive already in the user's locale from the grid.
--}}
@php
    $isLandscape = $orientation === 'landscape';
    $pageSize = ($paper === 'letter' ? 'letter' : 'A4').' '.($isLandscape ? 'landscape' : 'portrait');
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="UTF-8">
    <title>{{ $title }}</title>
    <style>
        @font-face { font-family: 'PO Noto Sans'; font-weight: normal; src: url('{{ $fonts['font_regular'] }}') format('truetype'); }
        @font-face { font-family: 'PO Noto Sans'; font-weight: bold; src: url('{{ $fonts['font_bold'] }}') format('truetype'); }

        @page { size: {{ $pageSize }}; margin: 10mm 10mm 14mm 10mm; }
        body, div, table, td, th, p { margin: 0; padding: 0; }
        body { font-family: 'PO Noto Sans', sans-serif; font-size: 8pt; line-height: 3.8mm; color: #000; }

        .head { width: 100%; border-collapse: collapse; margin-bottom: 4mm; }
        .head td { vertical-align: top; padding: 0; }
        .head img { display: block; width: 98.69mm; }
        .company-name { font-weight: bold; }
        .company-address { font-size: 7.5pt; }

        .title { font-size: 11pt; line-height: 5mm; font-weight: bold; margin-bottom: 1mm; }
        .count { font-size: 7.5pt; margin-bottom: 3mm; }
        .header-text { border: 0.35pt solid #555; padding: 1.6mm 2mm; margin-bottom: 3mm; white-space: pre-wrap; }

        .report { width: 100%; border-collapse: collapse; }
        .report thead { display: table-header-group; }
        .report th { border: 0.35pt solid #555; border-bottom: 1pt solid #000; font-weight: bold; padding: 1.2mm 1.4mm; vertical-align: bottom; }
        .report td { border: 0.35pt solid #555; padding: 1.1mm 1.4mm; vertical-align: top; word-wrap: break-word; }
        .report tr { page-break-inside: avoid; }
        .report .num { width: 8mm; text-align: center; }
        .align-left { text-align: left; }
        .align-center { text-align: center; }
        .align-right { text-align: right; }

        .footer { position: fixed; bottom: -9mm; left: 0; right: 0; font-size: 7pt; line-height: 3mm; }
    </style>
</head>
<body>
    <div class="footer">{{ $printedBy }}</div>

    <table class="head">
        <tr>
            <td>
                @if($letterhead['header_image'])
                    <img src="{{ $letterhead['header_image'] }}" alt="{{ $letterhead['name'] }}">
                @else
                    <div class="company-name">{{ $letterhead['name'] }}</div>
                    <div class="company-address">{{ $letterhead['address'] }}</div>
                @endif
            </td>
        </tr>
    </table>

    <div class="title">{{ $title }}</div>
    <div class="count">{{ $recordCount }}</div>

    @if($headerText !== '')
        <div class="header-text">{{ $headerText }}</div>
    @endif

    @if($showLines)
        <table class="report">
            <thead>
                <tr>
                    <th class="num">{{ __('table.print_dialog.report_number') }}</th>
                    @foreach($columns as $column)
                        <th class="align-{{ $column['align'] }}">{{ $column['label'] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $index => $cells)
                    <tr>
                        <td class="num">{{ $index + 1 }}</td>
                        @foreach($cells as $cellIndex => $cell)
                            <td class="align-{{ $columns[$cellIndex]['align'] }}">{{ $cell }}</td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
