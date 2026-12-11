{{--
    Gestión IA 24 h reminder (kind gia_reminder), one person (App\Mail\GestionIa\ReminderEmail): the checks of a delivery
    still waiting on them, and a link to the app's panel. Only the reader's checks; a check made for a request reaches its
    requester only. Colors, classes and contrast ratios: see emails/layout.blade.php. Every record text is printed with
    {{ }} (escaped). Only $url, $logoUrl and $headerUrl, built by PHP from APP_URL, go into an href or src. No names or
    e-mails of people.
--}}
@extends('emails.layout')

@section('title', 'Pruebas por verificar en '.$appName.' · '.$version)

@section('preheader', $appName.' · '.$version.': '.(count($checks) === 1 ? 'una prueba espera' : count($checks).' pruebas esperan').' tu verificación.')

@section('footer', 'Recibes este aviso por tu rol en Gestión IA, dentro de Gestión TI.')

@section('content')
<h1 class="em-title" style="margin: 0 0 6px; font-size: 22px; line-height: 28px; color: #2F3032;">{{ count($checks) === 1 ? 'Una prueba espera tu verificación' : 'Unas pruebas esperan tu verificación' }}</h1>
<p class="em-text" style="margin: 0 0 20px; font-size: 14px; line-height: 21px; color: #58595B;">En la versión {{ $version }} de {{ $appName }}, {{ count($checks) === 1 ? 'esta prueba lleva' : 'estas pruebas llevan' }} más de un día sin verificar. Pruébala y marca en el panel si funciona o no.</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td>
        <span class="em-chip" style="display: inline-block; padding: 3px 10px; background-color: #FCEDE4; color: #943E15; font-size: 12px; line-height: 18px; font-weight: bold;">{{ $version }}</span>
        <span class="em-chip" style="display: inline-block; padding: 3px 10px; background-color: #FCEDE4; color: #943E15; font-size: 12px; line-height: 18px; font-weight: bold;">Por verificar</span>
    </td>
</tr>
</table>

@if ($receivedAt !== '')
<p class="em-muted" style="margin: 14px 0 0; font-size: 13px; line-height: 19px; color: #6A6B6E;">Recibida el {{ $receivedAt }} (hora de Bogotá).</p>
@endif

<p class="em-title" style="margin: 20px 0 6px; font-size: 15px; line-height: 21px; font-weight: bold; color: #2F3032;">{{ count($checks) === 1 ? 'Tu prueba' : 'Tus pruebas' }}</p>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
@foreach ($checks as $index => $check)
<tr>
    <td class="em-line em-muted" width="28" valign="top" style="padding: 9px 8px 9px 0; border-top: 1px solid #E3E0DD; font-size: 13px; line-height: 19px; color: #6A6B6E;">{{ $index + 1 }}.</td>
    <td class="em-line em-title" valign="top" style="padding: 9px 0; border-top: 1px solid #E3E0DD; font-size: 14px; line-height: 19px; color: #2F3032;">{{ $check }}</td>
</tr>
@endforeach
</table>

@include('emails.button', ['href' => $url, 'label' => 'Abrir el panel', 'width' => 190])

<p class="em-muted" style="margin: 0; font-size: 12px; line-height: 18px; color: #6A6B6E;">Si el botón no abre, copia esta dirección en tu navegador: <a class="em-link" href="{{ $url }}" style="color: #943E15;">{{ $url }}</a></p>
@endsection
