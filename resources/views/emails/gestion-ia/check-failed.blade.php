{{--
    Gestión IA "check failed" (kind gia_check_failed), for the owner only (App\Mail\GestionIa\CheckFailedEmail).
    The check, its role, who verified (as a role, never a person), the reason, and links to the correction and to the
    delivery (B2). The screenshot is never attached, inlined or linked: it stays with the correction in the Tracker.
    Colors, classes and contrast ratios: see emails/layout.blade.php. Every record text is printed with {{ }} (escaped);
    the reason keeps its line breaks through `white-space: pre-line`. Only $correctionUrl, $deliveryUrl, $logoUrl and
    $headerUrl, built by PHP from APP_URL, go into an href or src.
--}}
@extends('emails.layout')

@section('title', 'Prueba fallida en '.$appName.' · '.$version)

@section('preheader', $appName.' · '.$version.': una prueba no funciona.')

@section('footer', 'Recibes este aviso porque administras las entregas de Gestión IA.')

@section('content')
<h1 class="em-title" style="margin: 0 0 6px; font-size: 22px; line-height: 28px; color: #2F3032;">Una prueba no funciona</h1>
<p class="em-text" style="margin: 0 0 20px; font-size: 14px; line-height: 21px; color: #58595B;">En la entrega {{ $version }} de {{ $appName }} marcaron una prueba como «No funciona». Se creó una corrección en el tablero de la app.</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td>
        <span class="em-chip" style="display: inline-block; padding: 3px 10px; background-color: #FCEDE4; color: #943E15; font-size: 12px; line-height: 18px; font-weight: bold;">{{ $version }}</span>
        <span class="em-chip" style="display: inline-block; padding: 3px 10px; background-color: #FCEDE4; color: #943E15; font-size: 12px; line-height: 18px; font-weight: bold;">No funciona</span>
    </td>
</tr>
</table>

@php
    $rows = array_values(array_filter([
        ['Prueba', $check],
        ['Rol', $role],
        ['Verificó', $verifier],
        ['Fecha', $verifiedAt],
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

@if ($reason !== '')
<p class="em-title" style="margin: 20px 0 6px; font-size: 15px; line-height: 21px; font-weight: bold; color: #2F3032;">Qué pasó</p>
<p class="em-text" style="margin: 0; font-size: 14px; line-height: 21px; color: #58595B; white-space: pre-line;">{{ $reason }}</p>
@endif

<p class="em-text" style="margin: 20px 0 0; font-size: 13px; line-height: 20px; color: #58595B;">La imagen adjunta queda en la corrección, dentro de Gestión TI.</p>

@include('emails.button', ['href' => $correctionUrl, 'label' => 'Ver la corrección', 'width' => 190])

<p class="em-muted" style="margin: 0 0 8px; font-size: 12px; line-height: 18px; color: #6A6B6E;">Si el botón no abre, copia esta dirección en tu navegador: <a class="em-link" href="{{ $correctionUrl }}" style="color: #943E15;">{{ $correctionUrl }}</a></p>
<p class="em-muted" style="margin: 0; font-size: 12px; line-height: 18px; color: #6A6B6E;">La entrega completa: <a class="em-link" href="{{ $deliveryUrl }}" style="color: #943E15;">{{ $deliveryUrl }}</a></p>
@endsection
