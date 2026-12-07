@if(!empty($data['rollup']))
@php
    $filed = (int) $data['rollup']['filed'];
    $delta = $filed - (int) $data['rollup']['previous'];
    $trend = $delta > 0 ? 'up '.$delta.' from the previous period' : ($delta < 0 ? 'down '.abs($delta).' from the previous period' : 'the same as the previous period');
@endphp
<p style="margin:12px 0 0 0;padding:10px 14px;border-radius:8px;background-color:#F0F6FE;color:#0A2A5E;font-size:14px;line-height:22px;"><strong>{{ number_format($filed) }} {{ $filed === 1 ? 'request' : 'requests' }} filed</strong> · {{ $trend }}</p>
@endif
