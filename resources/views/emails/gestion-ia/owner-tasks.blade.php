{{--
    Gestión IA weekly count for the owner of «Mis pendientes» (kind gia_owner_tasks, App\Mail\GestionIa\OwnerTasksEmail):
    the number of easy (level 1) pending tasks, the total pending and a link to the screen. Two integers only: no task's
    title, steps, why, office or id ever reaches this view. Colors, classes and contrast ratios: see
    emails/layout.blade.php. Only $url, $logoUrl and $headerUrl, built by PHP from APP_URL, go into an href or src.
--}}
@extends('emails.layout')

@section('title', 'Tus pendientes de la semana')

@section('preheader', ($easy === 1 ? '1 tarea fácil' : $easy.' tareas fáciles').' de '.$pending.' '.($pending === 1 ? 'pendiente' : 'pendientes').'.')

@section('footer', 'Recibes este aviso porque tu cuenta es la dueña de «Mis pendientes» en Gestión IA, dentro de Gestión TI.')

@section('content')
<h1 class="em-title" style="margin: 0 0 6px; font-size: 22px; line-height: 28px; color: #2F3032;">Tus pendientes de la semana</h1>
<p class="em-text" style="margin: 0 0 20px; font-size: 14px; line-height: 21px; color: #58595B;">Este es el resumen semanal de las tareas manuales que esperan por ti. Ábrelas en Gestión TI para ver los pasos.</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td class="em-line em-title" style="padding: 9px 0; border-top: 1px solid #E3E0DD; font-size: 15px; line-height: 21px; color: #2F3032;"><strong>{{ $easy === 1 ? '1 tarea fácil' : $easy.' tareas fáciles' }}</strong> (nivel 1)</td>
</tr>
<tr>
    <td class="em-line em-text" style="padding: 9px 0; border-top: 1px solid #E3E0DD; border-bottom: 1px solid #E3E0DD; font-size: 14px; line-height: 21px; color: #58595B;">{{ $pending === 1 ? '1 pendiente en total' : $pending.' pendientes en total' }}</td>
</tr>
</table>

@include('emails.button', ['href' => $url, 'label' => 'Abrir Mis pendientes', 'width' => 220])

<p class="em-muted" style="margin: 0; font-size: 12px; line-height: 18px; color: #6A6B6E;">Si el botón no abre, copia esta dirección en tu navegador: <a class="em-link" href="{{ $url }}" style="color: #943E15;">{{ $url }}</a></p>
@endsection
