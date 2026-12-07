<table class="ila-signatories">
  <tr>
    <td class="ila-signatory">
      <div class="ila-signatory-caption">Prepared by:</div>
      <div class="ila-signature-line">@if(!empty($signatures['prepared']['uri']))<img src="{{ $signatures['prepared']['uri'] }}" style="height:10mm;">@else&nbsp;@endif</div>
      <div class="ila-signatory-name"><b>{{ $preparedName ?? '' }}</b></div>
      <div class="ila-signatory-position">Subject Teacher</div>
      @if(!empty($signatures['prepared']['signed_on']))<div class="ila-signatory-signed">Signed: {{ $signatures['prepared']['signed_on'] }}</div>@endif
    </td>
    <td class="ila-signatory">
      <div class="ila-signatory-caption">Monitored by:</div>
      <div class="ila-signature-line">@if(!empty($signatures['coordinator']['uri']))<img src="{{ $signatures['coordinator']['uri'] }}" style="height:10mm;">@else&nbsp;@endif</div>
      <div class="ila-signatory-name"><b>{{ $coordinatorName ?? '' }}</b></div>
      <div class="ila-signatory-position">HR Coordinator</div>
      @if(!empty($signatures['coordinator']['signed_on']))<div class="ila-signatory-signed">Signed: {{ $signatures['coordinator']['signed_on'] }}</div>@endif
    </td>
    <td class="ila-signatory">
      <div class="ila-signatory-caption">Reviewed by:</div>
      <div class="ila-signature-line">@if(!empty($signatures['acidaa']['uri']))<img src="{{ $signatures['acidaa']['uri'] }}" style="height:10mm;">@else&nbsp;@endif</div>
      <div class="ila-signatory-name"><b>{{ $acidaaName ?? '' }}</b></div>
      <div class="ila-signatory-position">Assistant CID Chief for Academic Affairs</div>
      @if(!empty($signatures['acidaa']['signed_on']))<div class="ila-signatory-signed">Signed: {{ $signatures['acidaa']['signed_on'] }}</div>@endif
    </td>
    <td class="ila-signatory">
      <div class="ila-signatory-caption">Approved by:</div>
      <div class="ila-signature-line">@if(!empty($signatures['cid']['uri']))<img src="{{ $signatures['cid']['uri'] }}" style="height:10mm;">@else&nbsp;@endif</div>
      <div class="ila-signatory-name"><b>{{ $cidChiefName ?? '' }}</b></div>
      <div class="ila-signatory-position">CID Chief</div>
      @if(!empty($signatures['cid']['signed_on']))<div class="ila-signatory-signed">Signed: {{ $signatures['cid']['signed_on'] }}</div>@endif
    </td>
  </tr>
</table>
