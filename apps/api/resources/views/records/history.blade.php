<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Historia de {{ $customer['name'] }}</title>
    <style>
@include('records._styles')
        .next { page-break-before: always; }
        table.index { width: 100%; border-collapse: collapse; margin: 12px 18px 0; width: calc(100% - 36px); }
        table.index th { text-align: left; font-size: 8px; text-transform: uppercase; letter-spacing: .8px; color: #64748b; border-bottom: 1px solid #cbd5e1; padding: 5px 6px; }
        table.index td { font-size: 10px; border-bottom: 1px solid #e2e8f0; padding: 5px 6px; }
    </style>
</head>
<body>
    <div class="footer">
        @if ($document['footer'])<div class="brand">{{ $document['footer'] }}</div>@endif
        Documento generado el {{ $printedAt }} por {{ $printedBy }} · Información confidencial
    </div>

    <div class="header">
        @if ($document['logo'])<div class="logo"><img src="{{ $document['logo'] }}" alt=""></div>@endif
        <div class="kicker">Historia completa</div>
        <h1>{{ $customer['name'] }}</h1>
        <div class="company">{{ $company }} · {{ $client }} {{ $customer['code'] }}</div>
        <div style="clear: both;"></div>
    </div>

    <table class="index">
        <tr><th>N.º</th><th>Fecha</th><th>Ficha</th><th>{{ $pro }}</th><th>Estado</th></tr>
        @foreach ($items as $index => $item)
            <tr>
                <td>{{ $index + 1 }}</td>
                <td>{{ $item['record']['appointment']['starts_at'] ?? $item['record']['created_at'] ? \Illuminate\Support\Carbon::parse($item['record']['appointment']['starts_at'] ?? $item['record']['created_at'])->format('d/m/Y') : '—' }}</td>
                <td>{{ $item['record']['template_name'] }}@if ($item['record']['dependent']) · {{ $item['record']['dependent']['name'] }}@endif</td>
                <td>{{ $item['record']['professional'] ?? '—' }}</td>
                <td>{{ $item['record']['status'] === 'draft' ? 'Borrador' : 'Firmada' }}</td>
            </tr>
        @endforeach
    </table>

    @if ($hidden > 0)
        <div class="box">{{ $hidden === 1 ? 'Hay 1 ficha privada que no se incluye' : "Hay {$hidden} fichas privadas que no se incluyen" }}: solo puede verla quien la escribió.</div>
    @endif

    @foreach ($items as $item)
        <div class="next"></div>
        @include('records._record', ['record' => $item['record'], 'values' => $item['values'], 'signer' => $item['signer']])
    @endforeach
</body>
</html>
