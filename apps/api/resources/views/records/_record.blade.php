@php
    $toothStates = ['caries' => 'Caries', 'restored' => 'Restaurada', 'crown' => 'Corona', 'treatment' => 'En tratamiento', 'missing' => 'Ausente'];
    $statusLabels = ['draft' => 'Borrador', 'signed' => 'Firmada', 'locked' => 'Firmada'];
    $date = fn (?string $local) => $local ? \Illuminate\Support\Carbon::parse($local)->format('d/m/Y H:i') : '—';
    $day = fn (?string $value) => $value ? \Illuminate\Support\Carbon::parse($value)->format('d/m/Y') : '—';
    $isDraft = $record['status'] === 'draft';
@endphp
    <div class="header">
        @if ($document['logo'])<div class="logo"><img src="{{ $document['logo'] }}" alt=""></div>@endif
        <span class="badge">{{ $statusLabels[$record['status']] ?? $record['status'] }}</span>
        <div class="kicker">Ficha de atención</div>
        <h1>{{ $record['template_name'] ?? 'Ficha de atención' }}</h1>
        <div class="company">{{ $company }}</div>
        <div style="clear: both;"></div>
    </div>

    <table class="meta">
        <tr>
            <td>
                <div class="label">{{ $client }}</div>
                <div class="value">{{ $record['customer']['name'] ?? '—' }}</div>
                <div class="small">{{ $record['customer']['code'] ?? '' }}</div>
            </td>
            <td>
                <div class="label">Servicio</div>
                <div class="value">{{ $record['appointment']['service'] ?? '—' }}</div>
                <div class="small">Cita {{ $record['appointment']['code'] ?? '—' }}</div>
            </td>
            <td>
                <div class="label">Fecha de la atención</div>
                <div class="value">{{ $date($record['appointment']['starts_at'] ?? $record['created_at']) }}</div>
            </td>
        </tr>
        <tr>
            <td>
                <div class="label">{{ $pro }}</div>
                <div class="value">{{ $record['professional'] ?? '—' }}</div>
            </td>
            <td>
                @if ($record['dependent'])
                    <div class="label">{{ $dependentLabel }}</div>
                    <div class="value">{{ $record['dependent']['name'] }}</div>
                @endif
            </td>
            <td>
                <div class="label">Firmada</div>
                <div class="value">{{ $record['signed_at'] ? $date($record['signed_at']) : 'Aún no' }}</div>
                <div class="small">{{ $record['author'] }}</div>
            </td>
        </tr>
    </table>

    @if ($isDraft)
        <div class="draft">Esta ficha es un borrador: aún no está firmada y puede cambiar.</div>
    @endif

    <div class="fields">
        @foreach ($record['fields'] as $index => $field)
            @php $value = $values[$field['key']] ?? null; @endphp
            <div class="field">
                <div class="name">{{ str_pad((string) ($index + 1), 2, '0', STR_PAD_LEFT) }} · {{ $field['label'] }}</div>
                <div class="answer">
                    @if ($value === null || $value === '' || $value === [])
                        <span class="empty">Sin registrar</span>
                    @elseif ($field['type'] === 'boolean')
                        {{ $value ? 'Sí' : 'No' }}
                    @elseif ($field['type'] === 'multiselect')
                        @foreach ((array) $value as $option)<span class="chip">{{ $option }}</span>@endforeach
                    @elseif ($field['type'] === 'scale')
                        {{ $value }} de 10
                    @elseif ($field['type'] === 'date')
                        {{ $day($value) }}
                    @elseif ($field['type'] === 'next_control')
                        {{ $day(((array) $value)['date'] ?? null) }}
                    @elseif ($field['type'] === 'odontogram')
                        @foreach ((array) $value as $tooth => $state)<span class="chip">Pieza {{ $tooth }}: {{ is_array($state) ? collect($state)->map(fn ($s, $face) => ($toothStates[$s] ?? $s) . ' en ' . (\App\Support\RecordFields::FACES[$face] ?? $face))->implode(', ') : ($toothStates[$state] ?? $state) }}</span>@endforeach
                    @else
                        <span class="multiline">{{ is_scalar($value) ? $value : json_encode($value, JSON_UNESCAPED_UNICODE) }}</span>
                    @endif
                </div>
            </div>
        @endforeach
    </div>

    @if ($record['consent_text'])
        <div class="box">
            <h2>Consentimiento informado</h2>
            <div>{{ $record['consent_text'] }}</div>
            <div class="small" style="margin-top: 6px;">
                {{ $record['consent_accepted'] ? '☑ Aceptado por ' . ($record['customer']['name'] ?? 'el cliente') : '☐ Sin aceptar' }}
            </div>
        </div>
    @endif

    @if (count($record['addenda']) > 0)
        <div class="box">
            <h2>Notas agregadas</h2>
            @foreach ($record['addenda'] as $note)
                <div class="note">
                    <div style="white-space: pre-line;">{{ $note['note'] }}</div>
                    <div class="small">{{ $date($note['at']) }}{{ $note['by'] ? ' · ' . $note['by'] : '' }}</div>
                </div>
            @endforeach
        </div>
    @endif

    <table class="sign">
        <tr>
            <td>
                <div class="signature">@if ($signer['image'])<img src="{{ $signer['image'] }}" alt="">@endif</div>
                <div class="line">{{ $record['professional'] ?? $pro }}@if ($signer['license'])<br>{{ $signer['license'] }}@endif</div>
            </td>
            <td>
                <div class="signature">@if (!empty($signer['customer_image']))<img src="{{ $signer['customer_image'] }}" alt="">@endif</div>
                <div class="line">{{ $record['customer']['name'] ?? $client }}@if (!empty($signer['customer_image']) && !empty($record['customer_signed_at']))<br>Firmó el {{ $date($record['customer_signed_at']) }}@endif</div>
            </td>
        </tr>
    </table>
