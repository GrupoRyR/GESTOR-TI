{{--
    Gestión IA heartbeat notice for the owners (contract 1.5, App\Mail\GestionIa\BridgeSilenceEmail): the hub stopped
    calling the Tracker's change feed since a time. Only that time and the threshold in minutes reach this view: no token,
    request, name or address. Colors, classes and contrast ratios: see emails/layout.blade.php. Only $logoUrl and
    $headerUrl, built by PHP from APP_URL, go into a src.
--}}
@extends('emails.layout')

@section('title', 'El centro dejó de consultar Gestión TI')

@section('preheader', 'Sin consultas desde '.$since.'.')

@section('footer', 'Recibes este aviso porque eres administrador de Gestión IA en Gestión TI.')

@section('content')
<h1 class="em-title" style="margin: 0 0 6px; font-size: 22px; line-height: 28px; color: #2F3032;">El centro dejó de consultar Gestión TI</h1>
<p class="em-text" style="margin: 0 0 20px; font-size: 14px; line-height: 21px; color: #58595B;">El centro no consulta los cambios de Gestión IA desde hace más de {{ $minutes }} minutos en horario de trabajo. Mientras tanto, las marcas, solicitudes, respuestas y pruebas nuevas no le llegan.</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td class="em-line em-title" style="padding: 9px 0; border-top: 1px solid #E3E0DD; border-bottom: 1px solid #E3E0DD; font-size: 15px; line-height: 21px; color: #2F3032;">Última consulta: <strong>{{ $since }}</strong> (hora de Bogotá)</td>
</tr>
</table>

<p class="em-text" style="margin: 20px 0 0; font-size: 14px; line-height: 21px; color: #58595B;">Revisa que el equipo del centro esté encendido y que su proceso de consulta esté en marcha. Este aviso llega una sola vez por cada interrupción.</p>
@endsection
