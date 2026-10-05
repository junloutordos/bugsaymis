@if (! empty($blocks['prepared']['name']) || ! empty($blocks['checked']))
  <table class="sig">
    <tr><td colspan="3" style="padding-top:3mm;"><div class="siglbl">Prepared by:</div></td></tr>
    <tr>
      <td width="33%"><br><br><div class="signame">{{ $blocks['prepared']['name'] }}</div><div class="sigrole">{{ $blocks['prepared']['title'] }}</div></td>
      <td></td><td></td>
    </tr>
    @if (! empty($blocks['checked']))
      <tr><td colspan="3" style="padding-top:3mm;"><div class="siglbl">Checked by:</div></td></tr>
      @foreach ($blocks['checked'] as $row)
        <tr>
          @foreach ($row as $p)<td width="33%"><br><br><div class="signame">{{ $p['name'] }}</div><div class="sigrole">{{ $p['title'] }}</div></td>@endforeach
          @for ($i = count($row); $i < 3; $i++)<td></td>@endfor
        </tr>
      @endforeach
    @endif
  </table>
@endif
