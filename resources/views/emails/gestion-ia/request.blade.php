{{--
    Gestión IA request notice (kind gia_request), one view for every state that e-mails someone
    (App\Mail\GestionIa\RequestEmail decides the copy, the rows, the blocks and the link):
    - $rows: one-line facts (reference, kind, title, the requester's ROLE, version); $blocks: texts that may span lines
      (what is needed, the coordinator's question, the reason), kept with `white-space: pre-line`, never through HTML.
    - $note: what the reader does next; for the owner it says that authorizing needs signing in and tapping «Autorizar»
      (the link only opens B3).
    Colors, classes and contrast ratios: see emails/layout.blade.php. Every text is printed with {{ }} (escaped). Only $url,
    $logoUrl and $headerUrl, built by PHP from APP_URL, go into an href or src. No names or e-mails of people.
--}}
@extends('emails.layout')

@section('title', $headline)

@section('preheader', $preheader)

@section('footer', $reply)

@section('content')
<h1 class="em-title" style="margin: 0 0 6px; font-size: 22px; line-height: 28px; color: #2F3032;">{{ $headline }}</h1>
<p class="em-text" style="margin: 0 0 20px; font-size: 14px; line-height: 21px; color: #58595B;">{{ $intro }}</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">
<tr>
    <td>
        <span class="em-chip" style="display: inline-block; padding: 3px 10px; background-color: #FCEDE4; color: #943E15; font-size: 12px; line-height: 18px; font-weight: bold;">{{ $chip }}</span>
    </td>
</tr>
</table>

@if (count($rows) > 0)
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="margin-top: 14px;">
@foreach ($rows as [$label, $value])
<tr>
    <td class="em-line em-muted" width="140" valign="top" style="padding: 9px 12px 9px 0; border-top: 1px solid #E3E0DD; font-size: 13px; line-height: 19px; color: #6A6B6E;">{{ $label }}</td>
    <td class="em-line em-title" valign="top" style="padding: 9px 0; border-top: 1px solid #E3E0DD; font-size: 14px; line-height: 19px; color: #2F3032;">{{ $value }}</td>
</tr>
@endforeach
</table>
@endif

@foreach ($blocks as [$label, $text])
<p class="em-title" style="margin: 20px 0 6px; font-size: 15px; line-height: 21px; font-weight: bold; color: #2F3032;">{{ $label }}</p>
<p class="em-text" style="margin: 0; font-size: 14px; line-height: 21px; color: #58595B; white-space: pre-line;">{{ $text }}</p>
@endforeach

@if ($note !== '')
<p class="em-text" style="margin: 20px 0 0; font-size: 14px; line-height: 21px; color: #58595B;">{{ $note }}</p>
@endif

@include('emails.button', ['href' => $url, 'label' => $button, 'width' => 190])

<p class="em-muted" style="margin: 0; font-size: 12px; line-height: 18px; color: #6A6B6E;">Si el botón no abre, copia esta dirección en tu navegador: <a class="em-link" href="{{ $url }}" style="color: #943E15;">{{ $url }}</a></p>
@endsection
