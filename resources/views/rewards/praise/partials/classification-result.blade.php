@php($classificationTier = $nomination->qualification_snapshot['classification_tier'] ?? null)
@php($classificationValue = $nomination->qualification_snapshot['classification_value'] ?? null)
<table class="criteria">
    <thead><tr><th>Classification Field</th><th>Value</th><th>Tier</th></tr></thead>
    <tbody>
        <tr class="total-row">
            <td>{{ $classificationTier ? ucwords(str_replace('_', ' ', $nomination->awardType->classification_rule['field'] ?? '')) : '—' }}</td>
            <td>{{ $classificationValue ?? '—' }}</td>
            <td>{{ $classificationTier ?? 'Not yet classified' }}</td>
        </tr>
    </tbody>
</table>
