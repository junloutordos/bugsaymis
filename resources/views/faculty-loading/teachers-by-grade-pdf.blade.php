<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<style>
body { font-family:Arial,sans-serif; color:#1e293b; font-size:9pt; line-height:1.35; }
.title { text-align:center; font-weight:bold; font-size:12pt; color:#060e50; text-transform:uppercase; letter-spacing:0.5px; margin:0 0 3px; }
.subtitle { text-align:center; font-size:9pt; color:#475569; margin-bottom:10px; }
.grade-header { background:#334155; color:#fff; font-weight:bold; font-size:8.5pt; text-transform:uppercase; padding:4px 6px; margin-top:12px; }
.roster { width:100%; border-collapse:collapse; font-size:8pt; }
.roster th, .roster td { border:1px solid #64748b; padding:4px 5px; vertical-align:top; }
.roster th { background:#e2e8f0; text-transform:uppercase; font-size:7pt; text-align:left; }
.roster td.num { text-align:center; width:6%; }
.roster td.name { width:30%; font-weight:bold; }
.empty { text-align:center; font-style:italic; color:#475569; margin-top:20px; }
</style>
</head>
<body>

<div class="title">List of Teachers and Subjects Handled per Grade Level</div>
<div class="subtitle">{{ $termLabel }}</div>

@forelse ($groups as $group)
  <div class="grade-header">Grade {{ $group['grade'] }}</div>
  <table class="roster">
    <thead>
      <tr><th>#</th><th>Teacher</th><th>Subjects (Sections)</th></tr>
    </thead>
    <tbody>
      @foreach ($group['teachers'] as $i => $t)
        <tr>
          <td class="num">{{ $i + 1 }}</td>
          <td class="name">{{ $t['name'] }}</td>
          <td>
            @foreach ($t['subjects'] as $s)
              {{ $s['name'] }} <span style="color:#475569;">({{ implode(', ', $s['sections']) }})</span>@if (! $loop->last)<br>@endif
            @endforeach
          </td>
        </tr>
      @endforeach
    </tbody>
  </table>
@empty
  <div class="empty">No teaching assignments found for this term.</div>
@endforelse

</body>
</html>
