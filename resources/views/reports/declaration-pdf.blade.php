<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Formulario {{ $declaration->form_code }} · {{ $company['ruc'] }} · {{ $period['label'] }}</title>
    <style>
        @page { margin: 28px 32px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5px; color: #111827; }
        .header { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .header td { vertical-align: middle; }
        .brand { width: 46px; height: 46px; border-radius: 8px; text-align: center; line-height: 46px; color: #ffffff; font-size: 22px; font-weight: bold; }
        .brand-logo { max-width: 110px; max-height: 52px; }
        .studio { font-size: 14px; font-weight: bold; margin: 0 0 2px 0; }
        .muted { color: #4b5563; }
        .title { font-size: 16px; font-weight: bold; margin: 0 0 4px 0; }
        .meta { width: 100%; border-collapse: collapse; margin-bottom: 14px; }
        .meta td { border: 1px solid #d1d5db; padding: 5px 7px; }
        .meta .label { background: #f3f4f6; color: #374151; width: 18%; font-weight: bold; }
        h2 { font-size: 11px; margin: 13px 0 5px 0; padding: 4px 6px; color: #ffffff; }
        table.lines { width: 100%; border-collapse: collapse; }
        table.lines th { background: #f3f4f6; border: 1px solid #d1d5db; padding: 4px 6px; text-align: left; font-size: 8.5px; }
        table.lines td { border: 1px solid #e5e7eb; padding: 3px 6px; vertical-align: top; }
        table.lines td.field { width: 60px; font-family: 'DejaVu Sans Mono', monospace; font-weight: bold; }
        table.lines td.amount { width: 105px; text-align: right; font-family: 'DejaVu Sans Mono', monospace; }
        .note { color: #6b7280; font-size: 8px; }
        .overridden { color: #92400e; font-weight: bold; }
        .signature { margin-top: 28px; width: 320px; }
        .signature-line { border-top: 1px solid #111827; margin-top: 46px; padding-top: 5px; }
        .signature-name { font-weight: bold; }
        .footer { margin-top: 18px; font-size: 7.5px; color: #6b7280; border-top: 1px solid #e5e7eb; padding-top: 5px; }
        .warnings { margin-top: 12px; border: 1px solid #f59e0b; background: #fffbeb; padding: 7px 9px; }
        .warnings ul { margin: 4px 0 0 16px; padding: 0; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td style="width: 58px;">
                @if ($branding['logo_data_uri'])
                    <img class="brand-logo" src="{{ $branding['logo_data_uri'] }}" alt="Logo del estudio">
                @else
                    <div class="brand" style="background-color: {{ $branding['primary_color'] }};">
                        {{ mb_strtoupper(mb_substr($branding['studio_name'], 0, 1)) }}
                    </div>
                @endif
            </td>
            <td>
                <p class="studio">{{ $branding['studio_name'] }}</p>
                <p class="title">Formulario {{ $declaration->form_code }} · Declaración tributaria</p>
                <p class="muted" style="margin: 0;">
                    {{ $company['legal_name'] }} · RUC {{ $company['ruc'] }}
                </p>
            </td>
            <td style="text-align: right; vertical-align: top;">
                <span class="muted">Versión {{ $declaration->version }}</span><br>
                <strong>{{ $statusLabel }}</strong>
            </td>
        </tr>
    </table>

    <table class="meta">
        <tr>
            <td class="label">Período</td>
            <td>{{ $period['label'] }}@if ($period['from'] && $period['to']) ({{ $period['from'] }} — {{ $period['to'] }})@endif</td>
            <td class="label">RUC</td>
            <td>{{ $company['ruc'] }}</td>
        </tr>
        <tr>
            <td class="label">Contribuyente</td>
            <td>{{ $company['legal_name'] }}</td>
            <td class="label">Resolución</td>
            <td>{{ $resolution ?? '—' }}</td>
        </tr>
        <tr>
            <td class="label">Estado</td>
            <td>{{ $statusLabel }}</td>
            <td class="label">Huella</td>
            <td style="font-family: 'DejaVu Sans Mono', monospace; font-size: 7.5px;">{{ $declaration->checksum ?? '—' }}</td>
        </tr>
    </table>

    @foreach ($sections as $section)
        <h2 style="background-color: {{ $branding['primary_color'] }};">{{ $section['title'] }}</h2>
        <table class="lines">
            <thead>
                <tr>
                    <th>Casillero</th>
                    <th>Concepto</th>
                    <th style="text-align: right;">Valor</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($section['lines'] as $line)
                    <tr>
                        <td class="field">{{ $line['field'] }}</td>
                        <td>
                            {{ $line['label'] }}
                            @if ($line['overridden'])
                                <span class="overridden">· Confirmado por el contador</span>
                            @endif
                            @if ($line['note'])
                                <div class="note">{{ $line['note'] }}</div>
                            @endif
                        </td>
                        <td class="amount">{{ $line['value'] }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="3" class="muted">Sin casilleros en esta sección.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    @endforeach

    @if (count($validationFindings) > 0)
        <div class="warnings">
            <strong>Validaciones del SRI pendientes:</strong>
            <ul>
                @foreach ($validationFindings as $finding)
                    <li>{{ $finding }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="signature">
        <div class="signature-line">
            <div class="signature-name">{{ $branding['responsible_name'] }}</div>
            <div class="muted">{{ $branding['responsible_title'] }}</div>
            <div class="muted">Fecha: {{ $signatureDate }}</div>
        </div>
    </div>

    <div class="footer">
        Generado por {{ $branding['studio_name'] }} el {{ $generatedAt }} · Formulario {{ $declaration->form_code }} v{{ $declaration->version }} · Las cifras provienen de la declaración persistida ({{ $declaration->checksum ?? 'sin huella' }}).
    </div>
</body>
</html>
