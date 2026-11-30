@props(['action', 'summary', 'question', 'confirm', 'about' => null, 'method' => 'DELETE'])
{{--
    Two-step confirmation for an action that removes access or data (admin screens).
    A native disclosure, so it works without JavaScript: the summary is a danger button ("Rechazar…"); opening it shows
    the form with ONE sentence that says what happens and to whom ($question) and two buttons that say what they do
    ($confirm, and "Conservar"). "Conservar" is revealed and wired by header.js (it just closes the disclosure); without
    JavaScript the summary itself closes it.
    $about names the target for screen readers (sr-only) on both the summary and the confirm button.
    Everything printed goes through {{ }}; the caller passes plain text.
--}}
<details class="t-confirm-wrap">
    <summary class="g-btn t-danger list-none [&::-webkit-details-marker]:hidden">{{ $summary }}@if ($about)<span class="sr-only"> {{ $about }}</span>@endif</summary>
    <form method="POST" action="{{ $action }}" class="t-confirm">
        @csrf
        @method($method)
        <p>{{ $question }}</p>
        <div class="t-confirm__row">
            <button type="submit" class="g-btn t-danger">{{ $confirm }}@if ($about)<span class="sr-only"> {{ $about }}</span>@endif</button>
            <button type="button" class="g-btn" data-cancel hidden>Conservar</button>
        </div>
    </form>
</details>
