<x-mail::layout>
{{-- Header --}}
<x-slot:header>
<x-mail::header :url="config('app.url')">
{{ config('app.name') }}
</x-mail::header>
</x-slot:header>

{{-- Body --}}
{!! $slot !!}

{{-- Subcopy --}}
@isset($subcopy)
<x-slot:subcopy>
<x-mail::subcopy>
{!! $subcopy !!}
</x-mail::subcopy>
</x-slot:subcopy>
@endisset

{{-- Footer --}}
<x-slot:footer>
<x-mail::footer>
Sent automatically by Atlas, the PSHS-CRC Management Information System. Replies to this address are not monitored.

Philippine Science High School – Caraga Region Campus · Ampayon, Butuan City<br>
[mis.crc.pshs.edu.ph](https://mis.crc.pshs.edu.ph)
</x-mail::footer>
</x-slot:footer>
</x-mail::layout>
