<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
* { box-sizing:border-box; margin:0; padding:0; }
body { font-family: Arial, sans-serif; font-size:10.5pt; color:#1e293b; line-height:1.55; }
.title { text-align:center; font-size:15pt; font-weight:bold; color:#060e50; text-transform:uppercase; letter-spacing:2px; margin:6px 0 4px; }
.subtitle { text-align:center; font-size:11pt; font-weight:bold; margin-bottom:2px; }
.meta { text-align:center; font-size:9.5pt; color:#475569; margin-bottom:14px; }
h2 { font-size:10pt; text-transform:uppercase; letter-spacing:1px; color:#060e50; border-bottom:1px solid #cbd5e1; padding-bottom:2px; margin:14px 0 6px; }
p { margin:0 0 6px; text-align:justify; }
ul, ol { margin:0 0 6px 18px; }
li { margin-bottom:3px; }
table { width:100%; border-collapse:collapse; margin-top:4px; }
th { background:#eef2f7; font-size:9pt; text-align:left; padding:4px 6px; border:1px solid #cbd5e1; }
td { font-size:9.5pt; padding:4px 6px; border:1px solid #cbd5e1; vertical-align:top; }
.sig td { border:none; padding-top:34px; text-align:center; width:50%; }
.sigrole { font-size:8.5pt; color:#475569; }
.tx td { font-size:9pt; border:none; border-bottom:1px solid #eef2f7; }
.tx .t { width:8%; color:#64748b; white-space:nowrap; } .tx .s { width:20%; font-weight:bold; }
</style>
</head>
<body>
<div class="title">Minutes of the Meeting</div>
<div class="subtitle">{{ $meeting->title }}</div>
<div class="meta">
    {{ $meeting->started_at?->format('F j, Y') }} · {{ $meeting->started_at?->format('g:i A') }}@if($meeting->venue) · {{ $meeting->venue }}@endif
</div>
@if($draft)<div class="meta" style="color:#b45309;font-weight:bold;">DRAFT — NOT YET APPROVED</div>@endif

<h2>Attendees</h2>
<p>{{ implode('; ', $attendees) }}</p>

@if(!empty($content['summary']))
<h2>Summary</h2>
<p>{{ $content['summary'] }}</p>
@endif

@if(!empty($content['agenda_items']))
<h2>Agenda and Discussion</h2>
<ol>
@foreach($content['agenda_items'] as $a)
    <li><strong>{{ $a['title'] }}</strong>@if(!empty($a['discussion']))<br>{{ $a['discussion'] }}@endif</li>
@endforeach
</ol>
@endif

@if(!empty($content['decisions']))
<h2>Decisions</h2>
<ul>
@foreach($content['decisions'] as $d)
    <li>{{ $d['text'] }}</li>
@endforeach
</ul>
@endif

@if(count($actions))
<h2>Action Items</h2>
<table>
    <thead><tr><th style="width:8%">#</th><th>Task</th><th style="width:24%">Responsible</th><th style="width:20%">Due</th></tr></thead>
    <tbody>
    @foreach($actions as $i => $a)
        <tr><td>{{ $i + 1 }}</td><td>{{ $a['task'] }}</td><td>{{ $a['owner'] }}</td><td>{{ $a['due'] }}</td></tr>
    @endforeach
    </tbody>
</table>
@endif

@if(!empty($content['next_meeting']))
<h2>Next Meeting</h2>
<p>{{ $content['next_meeting'] }}</p>
@endif

<table class="sig" style="margin-top:10px">
    <tr>
        <td>
            <table style="width:75%;margin:0 auto"><tr><td style="border-top:1px solid #1e293b;padding:3px 0 0;font-weight:bold;text-align:center">{{ $meeting->organizer?->name }}&nbsp;</td></tr></table>
            <div class="sigrole">Prepared by / Recorder</div>
        </td>
        <td>
            <table style="width:75%;margin:0 auto"><tr><td style="border-top:1px solid #1e293b;padding:3px 0 0;font-weight:bold;text-align:center">&nbsp;</td></tr></table>
            <div class="sigrole">Presiding Officer</div>
        </td>
    </tr>
</table>

@if(count($transcript))
<pagebreak />
<h2>Appendix — Transcript</h2>
<table class="tx">
@foreach($transcript as $row)
    <tr><td class="t">{{ $row['time'] }}</td><td class="s">{{ $row['speaker'] }}</td><td>{{ $row['text'] }}</td></tr>
@endforeach
</table>
@endif
</body>
</html>
