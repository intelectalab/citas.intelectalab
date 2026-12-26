<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 26px 28px 40px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: {{ $fontSize }}px; color: #1f2937; }
        .header { background: {{ $color }}; color: {{ $onColor }}; padding: 12px 16px; }
        .header .logo { float: right; }
        .header .logo img { max-height: 34px; max-width: 140px; }
        .header .kicker { font-size: 8px; letter-spacing: 1.4px; text-transform: uppercase; opacity: .85; }
        .header h1 { font-size: 16px; margin: 3px 0 2px; }
        .header .company { font-size: 9.5px; opacity: .9; }
        .meta { background: #f8fafc; border-bottom: 1px solid #e2e8f0; padding: 7px 16px; font-size: 8.5px; color: #475569; }
        .meta div { margin: 1px 0; }
        .notice { margin: 8px 0 0; padding: 6px 10px; background: #fffbeb; border: 1px solid #fde68a; color: #92400e; font-size: 8.5px; }
        table.rows { width: 100%; border-collapse: collapse; margin-top: 10px; table-layout: auto; }
        table.rows th { background: {{ $color }}; color: {{ $onColor }}; font-size: {{ $fontSize - 0.5 }}px; text-align: left; padding: 5px 6px; }
        table.rows td { padding: 4px 6px; border-bottom: 1px solid #e2e8f0; vertical-align: top; word-wrap: break-word; }
        table.rows tr.zebra td { background: #f1f5f9; }
        table.rows .right { text-align: right; white-space: nowrap; }
        table.rows tr.total td { font-weight: bold; border-top: 2px solid {{ $color }}; border-bottom: none; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
        .part { margin-top: 12px; font-size: 8.5px; color: #475569; font-weight: bold; }
        .next { page-break-before: always; }
    </style>
</head>
<body>
    <div class="header">
        @if ($logo)<div class="logo"><img src="{{ $logo }}" alt=""></div>@endif
        <div class="kicker">{{ $kicker ?? 'Lista exportada' }}</div>
        <h1>{{ $title }}</h1>
        <div class="company">{{ $company }}</div>
        <div style="clear: both;"></div>
    </div>

    <div class="meta">
        <div><strong>Fecha:</strong> {{ $at }} · <strong>Exportado por:</strong> {{ $by }}</div>
        <div><strong>Qué se exportó:</strong> {{ $scope }}</div>
        <div><strong>Filtros:</strong> {{ $filters ? implode(' · ', $filters) : 'Sin filtros: la lista completa' }}</div>
    </div>

    @if ($notice)
        <div class="notice">{{ $notice }}</div>
    @endif

    @foreach ($blocks as $b => $cols)
        @if (count($blocks) > 1)
            <div class="part {{ $b > 0 ? 'next' : '' }}">Parte {{ $b + 1 }} de {{ count($blocks) }}: {{ implode(', ', array_map(fn ($i) => $headers[$i], array_slice($cols, $b > 0 ? 1 : 0))) }}</div>
        @endif
        <table class="rows">
            <thead>
                <tr>
                    @foreach ($cols as $i)
                        <th class="{{ ($align[$i] ?? 'left') === 'right' ? 'right' : '' }}">{{ $headers[$i] }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $r => $row)
                    <tr class="{{ $r % 2 === 1 ? 'zebra' : '' }}">
                        @foreach ($cols as $i)
                            <td class="{{ ($align[$i] ?? 'left') === 'right' ? 'right' : '' }}">{{ $row[$i] ?? '' }}</td>
                        @endforeach
                    </tr>
                @endforeach
                @if ($totals)
                    <tr class="total">
                        @foreach ($cols as $i)
                            <td class="{{ ($align[$i] ?? 'left') === 'right' ? 'right' : '' }}">{{ $totals[$i] ?? '' }}</td>
                        @endforeach
                    </tr>
                @endif
            </tbody>
        </table>
    @endforeach
</body>
</html>
