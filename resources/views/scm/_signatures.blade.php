{{-- Six-column base grid: 1 signatory spans all six (centred), 2 span three each, 3 span two each, so every row
     is spread evenly across the page and the rows line up with each other. --}}
@php($slot = fn ($p, $span) => '<td colspan="'.$span.'" width="'.round($span * 100 / 6, 3).'%"><div style="height:11mm;">&nbsp;</div><table align="center" style="width:52mm; border-collapse:collapse;"><tr><td class="sigs-line"><div class="sigs-name">'.e($p['name']).'</div><div class="sigs-role">'.e($p['title']).'</div></td></tr></table></td>')
@if (! empty($blocks['prepared']['name']) || ! empty($blocks['checked']))
  <table class="sigs">
    <tr>@for ($i = 0; $i < 6; $i++)<td width="16.667%" style="height:0; font-size:1pt;">&nbsp;</td>@endfor</tr>
    @if (! empty($blocks['prepared']['name']))
      <tr class="sigs-gap"><td colspan="6">&nbsp;</td></tr>
      <tr><td colspan="6" class="sigs-lbl">Prepared by</td></tr>
      <tr>{!! $slot($blocks['prepared'], 3) !!}<td colspan="3"></td></tr>
    @endif
    @if (! empty($blocks['checked']))
      <tr class="sigs-gap"><td colspan="6">&nbsp;</td></tr>
      <tr><td colspan="6" class="sigs-lbl">Checked by</td></tr>
      @foreach ($blocks['checked'] as $row)
        @php($n = min(count($row), 3))
        <tr>@foreach (array_slice($row, 0, 3) as $p){!! $slot($p, intdiv(6, $n)) !!}@endforeach</tr>
      @endforeach
    @endif
  </table>
@endif
