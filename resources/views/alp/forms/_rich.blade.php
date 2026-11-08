{{--
    Prints a formatted-text field (sanitized allow-list HTML, or legacy plain text split into paragraphs).
    Params: $value (string), $class (string, optional — e.g. 'body-justify' for the letters).
--}}
@php($richHtml = \App\Services\ALP\AlpRichText::clean($value ?? ''))
@if($richHtml !== '')<div class="rich {{ $class ?? '' }}">{!! $richHtml !!}</div>@endif
