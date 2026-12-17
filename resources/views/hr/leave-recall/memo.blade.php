<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<style>
  body { font-family: 'Times New Roman', serif; font-size: 11.5pt; color: #111; line-height: 1.45; }
  h1 { font-size: 15pt; letter-spacing: 3px; text-align: center; margin: 0 0 14px; }
  table.meta { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
  table.meta td { padding: 3px 0; vertical-align: top; }
  table.meta td.k { width: 70px; font-weight: bold; }
  hr { border: 0; border-top: 1px solid #333; margin: 8px 0 14px; }
  p { margin: 0 0 10px; text-align: justify; }
  ul.dates { margin: 0 0 10px 18px; padding: 0; }
  .box { border: 1px solid #555; padding: 8px 10px; margin: 0 0 12px; }
  .label { font-size: 9pt; text-transform: uppercase; letter-spacing: 1px; color: #444; }
  .sign { margin-top: 26px; width: 55%; margin-left: 45%; text-align: center; }
  .sign img { height: 46px; }
  .sign .name { font-weight: bold; text-transform: uppercase; border-top: 1px solid #111; padding-top: 3px; }
  .ack { margin-top: 28px; font-size: 10.5pt; }
  .ack .line { border-bottom: 1px solid #111; width: 55%; height: 22px; }
  .ref { text-align: right; font-size: 9.5pt; color: #444; margin-bottom: 6px; }
</style>
</head>
<body>
  <div class="ref">Recall No. {{ $recall->recall_no }}</div>
  <h1>MEMORANDUM</h1>

  <table class="meta">
    <tr><td class="k">TO</td><td>: <strong>{{ $employeeName }}</strong>@if($division), {{ $division }}@endif</td></tr>
    <tr><td class="k">FROM</td><td>: <strong>{{ $directorName }}</strong>, Campus Director</td></tr>
    @if($chiefName)<tr><td class="k">THRU</td><td>: {{ $chiefName }}, Division Chief (recommending)</td></tr>@endif
    <tr><td class="k">DATE</td><td>: {{ $issuedOn }}</td></tr>
    <tr><td class="k">SUBJECT</td><td>: <strong>Recall from {{ $leaveType }}</strong></td></tr>
  </table>
  <hr>

  <p>In the exigency of the service, you are hereby <strong>recalled to duty</strong> and your approved {{ $leaveType }} is cancelled for the following date(s):</p>
  <ul class="dates">
    @foreach($dates as $d)<li>{{ $d }}</li>@endforeach
  </ul>

  <div class="box">
    <div class="label">Exigency of service</div>
    {{ $recall->exigency }}
  </div>

  <p>The day(s) recalled will be restored to your leave credits ({{ rtrim(rtrim(number_format((float) $recall->credits_restored, 3), '0'), '.') ?: '0' }} day(s) restored). Any part of your leave not listed above stays in effect.</p>
  <p>Please report for work on the first date listed and acknowledge receipt of this order below.</p>

  <div class="sign">
    @if($signatureUri)<img src="{{ $signatureUri }}" alt="">@else<div style="height:46px"></div>@endif
    <div class="name">{{ $directorName }}</div>
    <div>Campus Director</div>
  </div>

  <div class="ack">
    Acknowledged by:
    <div class="line"></div>
    <div>{{ $employeeName }} &nbsp;·&nbsp; Date: ____________________</div>
  </div>
</body>
</html>
