{{--
    "Resumen diario". Colors and contrast ratios: see emails/layout.blade.php.
    Every dynamic value is printed with {{ }} (escaped). The only URLs are $homeUrl, $logoUrl and the per-app
    links, all built by the PHP side from APP_URL and the routes. Actors are names, never e-mail addresses.
--}}
@extends('emails.layout')

@section('title', 'Resumen diario · '.$dateLabel)

@section('preheader', $preheader)

@section('content')
<h1 class="em-title" style="margin: 0 0 6px; font-size: 22px; line-height: 28px; color: #2F3032;">Resumen diario</h1>
<p class="em-text" style="margin: 0 0 20px; font-size: 14px; line-height: 21px; color: #58595B;">{{ $dateLabel }} · cambios registrados desde el último resumen.</p>
@if ($notice !== null)
<p class="em-text" style="margin: 0 0 20px; padding: 8px 12px; border-left: 4px solid #F26522; font-size: 13px; line-height: 19px; color: #58595B;">{{ $notice }}</p>
@endif

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    @foreach ([['new_apps', 'Aplicaciones nuevas'], ['apps_changed', 'Aplicaciones con cambios'], ['comments', 'Comentarios'], ['priority_changes', 'Cambios de prioridad']] as [$metric, $label])
    <td class="em-line" width="25%" valign="top" style="padding: 10px 8px 10px 0; border-top: 4px solid #F26522;">
        <div class="em-title" data-metric="{{ $metric }}" style="font-size: 26px; line-height: 32px; font-weight: bold; color: #2F3032;">{{ $counts[$metric] }}</div>
        <div class="em-muted" style="font-size: 12px; line-height: 16px; color: #6A6B6E;">{{ $label }}</div>
    </td>
    @endforeach
</tr>
</table>

@if (count($newApps) > 0)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td style="padding: 22px 0 6px; font-size: 16px; line-height: 22px; font-weight: bold; color: #2F3032;" class="em-title">Aplicaciones nuevas</td>
</tr>
@foreach ($newApps as $newApp)
<tr>
    <td class="em-line em-text" style="padding: 8px 0; border-top: 1px solid #E3E0DD; font-size: 14px; line-height: 20px; color: #58595B;">
        @if ($newApp['url'] !== null)
        <a class="em-link" href="{{ $newApp['url'] }}" style="color: #943E15; font-weight: bold;">{{ $newApp['code'] }} · {{ $newApp['name'] }}</a>
        @else
        <span class="em-title" style="font-weight: bold; color: #2F3032;">{{ $newApp['code'] }} · {{ $newApp['name'] }}</span>
        @endif
        <br>Creada por {{ $newApp['creator'] }}
    </td>
</tr>
@endforeach
@if ($newAppsMore > 0)
<tr>
    <td class="em-line em-muted" style="padding: 8px 0; border-top: 1px solid #E3E0DD; font-size: 13px; line-height: 19px; color: #6A6B6E;">y {{ $newAppsMore }} {{ $newAppsMore === 1 ? 'aplicación nueva' : 'aplicaciones nuevas' }} más; consulta el tracker.</td>
</tr>
@endif
</table>
@endif

@if (count($blocks) > 0)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td class="em-title" style="padding: 22px 0 6px; font-size: 16px; line-height: 22px; font-weight: bold; color: #2F3032;">Cambios por aplicación</td>
</tr>
@foreach ($blocks as $block)
<tr>
    <td class="em-line" style="padding: 14px 0 4px; border-top: 1px solid #E3E0DD; font-size: 14px; line-height: 20px; font-weight: bold;">
        @if ($block['url'] !== null)
        <a class="em-link" href="{{ $block['url'] }}" style="color: #943E15;">{{ $block['title'] }}</a>
        @else
        <span class="em-title" style="color: #2F3032;">{{ $block['title'] }}</span>
        @endif
    </td>
</tr>
@if ($block['moreLine'] !== null)
<tr>
    <td class="em-muted" style="padding: 3px 0 3px 12px; font-size: 13px; line-height: 19px; color: #6A6B6E;">{{ $block['moreLine'] }}</td>
</tr>
@endif
@foreach ($block['lines'] as $line)
<tr>
    <td class="em-text" style="padding: 3px 0 3px 12px; font-size: 13px; line-height: 19px; color: #58595B;">{{ $line }}</td>
</tr>
@endforeach
@endforeach
@if ($omittedLine !== null)
<tr>
    <td class="em-line em-muted" style="padding: 14px 0 4px; border-top: 1px solid #E3E0DD; font-size: 13px; line-height: 19px; color: #6A6B6E;">{{ $omittedLine }}</td>
</tr>
@endif
</table>
@endif

@if (count($reorders) > 0)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td class="em-title" style="padding: 22px 0 6px; font-size: 16px; line-height: 22px; font-weight: bold; color: #2F3032;">Reordenamiento de prioridades</td>
</tr>
@foreach ($reorders as $reorder)
<tr>
    <td class="em-line em-text" style="padding: 8px 0; border-top: 1px solid #E3E0DD; font-size: 13px; line-height: 19px; color: #58595B;">{{ $reorder }}</td>
</tr>
@endforeach
</table>
@endif

@include('emails.button', ['href' => $homeUrl, 'label' => 'Abrir el tracker', 'width' => 190])
@endsection
