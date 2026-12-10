<!doctype html><html><head><meta charset="utf-8">@include('alp.seaap.style')</head><body>
<div class="page-body">
<h1>STUDENT EVALUATION OF ALP ADVISER PERFORMANCE</h1>
<div class="meta">{{ $period->term?->name }}, S.Y. {{ $period->schoolYear?->name }}</div>
<table>
<tr><th style="width:22%">Adviser</th><td>{{ $result['adviser'] }}</td><th style="width:18%">Club</th><td>{{ $result['club'] }}</td></tr>
<tr><th>Respondents</th><td>{{ $result['respondents'] }} of {{ $result['eligible'] }} members</td><th>Overall rating</th><td><strong>{{ $result['overall'] === null ? '—' : number_format($result['overall'], 2) }}</strong> out of 5</td></tr>
</table>

<h2>A. Performance indicators</h2>
<table>
<thead><tr><th>Indicator</th><th class="num" style="width:14%">Mean</th></tr></thead>
<tbody>
@foreach($result['dimensions'] as $dimension)
<tr class="strong"><td>{{ $dimension['title'] }}</td><td class="num">{{ $dimension['mean'] === null ? '—' : number_format($dimension['mean'], 2) }}</td></tr>
@foreach($dimension['items'] as $item)
<tr><td>{{ $item['number'] }}. {{ $item['text'] }}</td><td class="num">{{ $item['mean'] === null ? '—' : number_format($item['mean'], 2) }}</td></tr>
@endforeach
@endforeach
</tbody>
</table>

<h2>B. Open-ended responses</h2>
@if($result['comments_withheld'])
<p class="note">Written comments are shown only when at least {{ $result['minimum_for_comments'] }} students have answered, to protect their identities.</p>
@else
@foreach(['strengths', 'suggestions'] as $field)
<p><strong>{{ config("seaap.questions.{$field}") }}</strong></p>
@if($result['comments'][$field])<ul>@foreach($result['comments'][$field] as $comment)<li>{{ $comment['text'] }}</li>@endforeach</ul>@else<p class="note">No comments to show.</p>@endif
@endforeach
@endif

<div class="footer">Scale: 5 Always, 4 Often, 3 Sometimes, 2 Seldom, 1 Rarely. Responses are anonymous and reported in aggregate (RA 10173). Printed from Atlas on {{ now()->format('F j, Y g:i A') }}.</div>
</div>
</body></html>
