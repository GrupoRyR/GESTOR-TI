{{--
    "Nueva aplicación registrada". Colors and contrast ratios: see emails/layout.blade.php.
    Every dynamic value is printed with {{ }} (escaped); nothing from the app's data goes into an href or src
    except $url and $logoUrl, which the PHP side builds from APP_URL and the route.
--}}
@extends('emails.layout')

@section('title', 'Nueva aplicación '.$code.' · '.$name)

@section('preheader', $code.' · '.$name.': nueva aplicación registrada por '.$creator.'.')

@if ($canReply)
@section('reply-note', 'Puedes responder a este correo: tu respuesta se publicará como comentario en la aplicación. No cambia el estado ni la prioridad.')
@endif

@section('content')
<h1 class="em-title" style="margin: 0 0 6px; font-size: 22px; line-height: 28px; color: #2F3032;">Nueva aplicación registrada</h1>
<p class="em-text" style="margin: 0 0 20px; font-size: 14px; line-height: 21px; color: #58595B;">Creada por {{ $creator }}.</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td>
        <span class="em-chip" style="display: inline-block; padding: 3px 10px; background-color: #FCEDE4; color: #943E15; font-size: 12px; line-height: 18px; font-weight: bold;">{{ $code }}</span>
        <span class="em-chip" style="display: inline-block; padding: 3px 10px; background-color: #FCEDE4; color: #943E15; font-size: 12px; line-height: 18px; font-weight: bold;">{{ $status }}</span>
    </td>
</tr>
<tr>
    <td class="em-title" style="padding: 10px 0 14px; font-size: 18px; line-height: 24px; font-weight: bold; color: #2F3032;">{{ $name }}</td>
</tr>
</table>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td class="em-line em-muted" width="140" valign="top" style="padding: 9px 12px 9px 0; border-top: 1px solid #E3E0DD; font-size: 13px; line-height: 19px; color: #6A6B6E;">Avance</td>
    <td class="em-line em-title" valign="top" style="padding: 9px 0; border-top: 1px solid #E3E0DD; font-size: 14px; line-height: 19px; color: #2F3032;">
        {{ $progress }} %
        <table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
        <tr>
            <td colspan="2" height="6" style="height: 6px; font-size: 1px; line-height: 6px;">&nbsp;</td>
        </tr>
        <tr>
            @if ($progress > 0)
            <td width="{{ $progress }}%" height="6" bgcolor="#C6531C" style="background-color: #C6531C; height: 6px; font-size: 1px; line-height: 1px;">&nbsp;</td>
            @endif
            @if ($progress < 100)
            <td class="em-track" width="{{ 100 - $progress }}%" height="6" bgcolor="#E3E0DD" style="background-color: #E3E0DD; height: 6px; font-size: 1px; line-height: 1px;">&nbsp;</td>
            @endif
        </tr>
        </table>
    </td>
</tr>
@foreach ($rows as [$label, $value])
<tr>
    <td class="em-line em-muted" width="140" valign="top" style="padding: 9px 12px 9px 0; border-top: 1px solid #E3E0DD; font-size: 13px; line-height: 19px; color: #6A6B6E;">{{ $label }}</td>
    <td class="em-line em-title" valign="top" style="padding: 9px 0; border-top: 1px solid #E3E0DD; font-size: 14px; line-height: 19px; color: #2F3032;">{{ $value }}</td>
</tr>
@endforeach
@if ($excerpt !== '')
<tr>
    <td class="em-line em-muted" width="140" valign="top" style="padding: 9px 12px 9px 0; border-top: 1px solid #E3E0DD; font-size: 13px; line-height: 19px; color: #6A6B6E;">Descripción</td>
    <td class="em-line em-text" data-excerpt="1" valign="top" style="padding: 9px 0; border-top: 1px solid #E3E0DD; font-size: 14px; line-height: 21px; color: #58595B;">{{ $excerpt }}</td>
</tr>
@endif
</table>

@include('emails.button', ['href' => $url, 'label' => 'Ver la aplicación'])

<p class="em-muted" style="margin: 0; font-size: 12px; line-height: 18px; color: #6A6B6E;">Si el botón no abre, copia esta dirección en tu navegador: <a class="em-link" href="{{ $url }}" style="color: #943E15;">{{ $url }}</a></p>
@endsection
