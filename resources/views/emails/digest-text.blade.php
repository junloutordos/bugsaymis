{{ $content['type_name'] }} · {{ $content['period_label'] }}

Hello {{ $firstName }},

{{ $content['lead'] ?? '' }}
@if(!empty($content['editors_note']))

{{ $content['editors_note'] }}
@endif
@if(!empty($content['kpis']))

@foreach($content['kpis'] as $kpi){{ $kpi['label'] }}: {{ $kpi['value'] }}
@endforeach
@endif
@php $group = null; @endphp
@foreach($content['blocks'] as $block)
@if(!empty($block['group']) && $block['group'] !== $group)
@php $group = $block['group']; @endphp

### {{ $group }} ###
@endif
@foreach($block['data']['groups'] ?? [['label' => $block['label'], 'items' => $block['data']['items'] ?? []]] as $part)

== {{ $part['label'] }} ==
@foreach($part['items'] as $item)
- {{ $item['title'] }}@if(!empty($item['meta'])) ({{ $item['meta'] }})@endif {{ $item['url'] }}
@endforeach
@endforeach
@foreach($block['data']['kpis'] ?? [] as $kpi)
- {{ $kpi['label'] }}: {{ $kpi['value'] }}
@endforeach
@if(!empty($block['data']['leave_balance_note']))- Leave balance: {{ $block['data']['leave_balance_note'] }}
@endif
@if(!empty($block['data']['dtr_status']))- Latest DTR: {{ $block['data']['dtr_status'] }}
@endif
@if(!empty($block['data']['rollup']))- Requests filed: {{ $block['data']['rollup']['filed'] }} (previous period: {{ $block['data']['rollup']['previous'] }})
@endif
@endforeach

View in browser: {{ $browserUrl }}
Manage digest preferences: {{ $preferencesUrl }}
Unsubscribe from this digest: {{ $unsubscribeUrl }}
