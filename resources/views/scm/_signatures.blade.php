@if (! empty($blocks['prepared']['name']) || ! empty($blocks['checked']))
  <table class="sig">
    <tr><td colspan="3"><div class="siglbl">Prepared by:</div></td></tr>
    <tr>
      <td width="33%"><div style="height:9mm;font-size:1pt;">&nbsp;</div><div class="sigline">{{ $blocks['prepared']['name'] }}</div><div class="sigrole">{{ $blocks['prepared']['title'] }}</div></td>
      <td></td><td></td>
    </tr>
    @if (! empty($blocks['checked']))
      <tr><td colspan="3"><div class="siglbl">Checked by:</div></td></tr>
      @foreach ($blocks['checked'] as $row)
        <tr>
          @foreach ($row as $p)<td width="33%"><div style="height:9mm;font-size:1pt;">&nbsp;</div><div class="sigline">{{ $p['name'] }}</div><div class="sigrole">{{ $p['title'] }}</div></td>@endforeach
          @for ($i = count($row); $i < 3; $i++)<td></td>@endfor
        </tr>
      @endforeach
    @endif
  </table>
@endif
