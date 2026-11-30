{{--
    Gestión IA "new delivery" (kind gia_delivery), one view for the three audiences (App\Mail\GestionIa\DeliveryEmail):
    - $owner: every row, every check with its role, the technical report, and a link to the delivery (B2);
    - otherwise (area or TI): what changed and only the reader's checks, with a link to the app's panel; TI also gets
      $report, the area never does (DeliveryEmail passes it empty).
    Colors, classes and contrast ratios: see emails/layout.blade.php. Every record text is printed with {{ }} (escaped);
    multi-line texts keep their line breaks through `white-space: pre-line`, never through HTML. Only $url, $logoUrl and
    $headerUrl, built by PHP from APP_URL, go into an href or src. No names or e-mails of people.
--}}
@extends('emails.layout')

@section('title', ($rolledBack ? 'Vuelta atrás en ' : 'Nueva entrega de ').$appName.' · '.$version)

@section('preheader', $rolledBack ? $appName.' volvió a la versión anterior.' : ($owner ? $appName.' · '.$version.': '.$summary : $appName.' tiene una versión nueva para revisar.'))

@section('footer', $owner ? 'Recibes este aviso porque administras las entregas de Gestión IA.' : 'Recibes este aviso por tu rol en '.$appName.'.')

@section('content')
@if ($rolledBack)
<h1 class="em-title" style="margin: 0 0 6px; font-size: 22px; line-height: 28px; color: #2F3032;">Vuelta atrás</h1>
<p class="em-text" style="margin: 0 0 20px; font-size: 14px; line-height: 21px; color: #58595B;">La entrega {{ $version }} de {{ $appName }} no quedó bien y se volvió a la versión anterior. No hay nada que verificar.</p>
@elseif ($owner)
<h1 class="em-title" style="margin: 0 0 6px; font-size: 22px; line-height: 28px; color: #2F3032;">Nueva entrega</h1>
<p class="em-text" style="margin: 0 0 20px; font-size: 14px; line-height: 21px; color: #58595B;">{{ $appName }} tiene una versión nueva con {{ count($checks) }} {{ count($checks) === 1 ? 'prueba' : 'pruebas' }} por verificar.</p>
@else
<h1 class="em-title" style="margin: 0 0 6px; font-size: 22px; line-height: 28px; color: #2F3032;">Versión nueva de {{ $appName }}</h1>
<p class="em-text" style="margin: 0 0 20px; font-size: 14px; line-height: 21px; color: #58595B;">
    @if (count($checks) > 0)
    Revisa {{ count($checks) === 1 ? 'esta prueba' : 'estas pruebas' }} y marca si funciona o no en el panel de la app.
    @else
    Te contamos qué cambió.
    @endif
</p>
@endif

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td>
        <span class="em-chip" style="display: inline-block; padding: 3px 10px; background-color: #FCEDE4; color: #943E15; font-size: 12px; line-height: 18px; font-weight: bold;">{{ $version }}</span>
        @if ($owner)
        <span class="em-chip" style="display: inline-block; padding: 3px 10px; background-color: #FCEDE4; color: #943E15; font-size: 12px; line-height: 18px; font-weight: bold;">{{ $rolledBack ? 'Vuelta atrás' : 'Desplegada' }}</span>
        @endif
    </td>
</tr>
</table>

@if ($owner)
@php
    $rows = array_values(array_filter([
        ['Versión anterior', $previous],
        ['Fecha', $deployedAt],
        ['Resumen', $summary],
        ['QA antes', $qaBefore],
        ['QA después', $qaAfter],
    ], fn (array $row) => $row[1] !== ''));
@endphp
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top: 14px;">
@foreach ($rows as [$label, $value])
<tr>
    <td class="em-line em-muted" width="140" valign="top" style="padding: 9px 12px 9px 0; border-top: 1px solid #E3E0DD; font-size: 13px; line-height: 19px; color: #6A6B6E;">{{ $label }}</td>
    <td class="em-line em-title" valign="top" style="padding: 9px 0; border-top: 1px solid #E3E0DD; font-size: 14px; line-height: 19px; color: #2F3032;">{{ $value }}</td>
</tr>
@endforeach
</table>
@endif

@if ($changes !== '')
<p class="em-title" style="margin: 20px 0 6px; font-size: 15px; line-height: 21px; font-weight: bold; color: #2F3032;">Qué cambió</p>
<p class="em-text" style="margin: 0; font-size: 14px; line-height: 21px; color: #58595B; white-space: pre-line;">{{ $changes }}</p>
@endif

@if (count($checks) > 0)
<p class="em-title" style="margin: 20px 0 6px; font-size: 15px; line-height: 21px; font-weight: bold; color: #2F3032;">{{ $owner ? 'Pruebas' : (count($checks) === 1 ? 'Tu prueba' : 'Tus pruebas') }}</p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
@foreach ($checks as $index => $check)
<tr>
    <td class="em-line em-muted" width="28" valign="top" style="padding: 9px 8px 9px 0; border-top: 1px solid #E3E0DD; font-size: 13px; line-height: 19px; color: #6A6B6E;">{{ $index + 1 }}.</td>
    <td class="em-line em-title" valign="top" style="padding: 9px 0; border-top: 1px solid #E3E0DD; font-size: 14px; line-height: 19px; color: #2F3032;">
        {{ $check['text'] }}
        @if ($owner)
        <br><span class="em-muted" style="font-size: 12px; line-height: 18px; color: #6A6B6E;">{{ $check['role'] }}</span>
        @endif
    </td>
</tr>
@endforeach
</table>
@endif

@if ($report !== '')
<p class="em-title" style="margin: 20px 0 6px; font-size: 15px; line-height: 21px; font-weight: bold; color: #2F3032;">Informe técnico</p>
<p class="em-text" style="margin: 0; font-size: 13px; line-height: 20px; color: #58595B; white-space: pre-line;">{{ $report }}</p>
@endif

@include('emails.button', ['href' => $url, 'label' => $owner ? 'Ver la entrega' : 'Abrir el panel', 'width' => 190])

<p class="em-muted" style="margin: 0; font-size: 12px; line-height: 18px; color: #6A6B6E;">Si el botón no abre, copia esta dirección en tu navegador: <a class="em-link" href="{{ $url }}" style="color: #943E15;">{{ $url }}</a></p>
@endsection
