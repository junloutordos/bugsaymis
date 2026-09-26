<!DOCTYPE html>
<html>
<head>
<style>
    body { font-family: helvetica, sans-serif; font-size: 10pt; color: #1a1a1a; }
    .header-block { text-align: center; margin-bottom: 12px; }
    .header-block h1 { font-size: 12pt; margin: 0; }
    .header-block h2 { font-size: 11pt; margin: 4px 0 0; }
    .photo-box { border: 1px solid #333; width: 90px; height: 110px; float: right; text-align: center; font-size: 8pt; color: #888; padding-top: 45px; }
    .field-row { margin: 4px 0; }
    .field-row label { font-weight: bold; }
    table.criteria { width: 100%; border-collapse: collapse; margin-top: 10px; }
    table.criteria th, table.criteria td { border: 1px solid #333; padding: 6px; vertical-align: top; font-size: 9pt; }
    table.criteria th { background: #f0f0f0; text-align: left; }
    .weight-col { width: 12%; text-align: center; }
    .total-row { font-weight: bold; background: #f7f7f7; }
    .signatures { margin-top: 20px; width: 100%; }
    .signatures td { width: 33%; text-align: center; padding-top: 30px; border-top: 1px solid #333; font-size: 9pt; }
    .checklist { margin-top: 8px; font-size: 9pt; }
    .footer-code { font-size: 7pt; color: #888; margin-top: 10px; }
</style>
</head>
<body>
    <div class="header-block">
        <h1>PHILIPPINE SCIENCE HIGH SCHOOL — CARAGA REGION CAMPUS</h1>
        <h2>Program on Awards and Incentives for Service Excellence (PRAISE)</h2>
        <h2>{{ $nomination->awardType->name }}</h2>
        @if($nomination->awardType->official_form_no)
            <p style="font-size:9pt;color:#666;">{{ $nomination->awardType->official_form_no }}</p>
        @endif
    </div>

    <div class="photo-box">Photo of nominee</div>

    <div class="field-row"><label>Name of Nominee:</label> {{ $nomination->nominee->name ?? implode(', ', $nomination->team_members ?? []) }}</div>
    <div class="field-row"><label>Period:</label> {{ $nomination->period ?? '—' }}</div>

    @if($nomination->qualification_snapshot)
        <div class="checklist">
            <div>IPCR / VS rating for last {{ $nomination->awardType->min_vs_rating_periods ?? 0 }} period(s): {{ ($nomination->qualification_snapshot['vs_rating_ok'] ?? false) ? 'Yes' : 'No' }}</div>
            <div>Years employed &ge; {{ $nomination->awardType->min_years_employed ?? 0 }}: {{ ($nomination->qualification_snapshot['years_employed_ok'] ?? false) ? 'Yes' : 'No' }}</div>
            <div>No pending administrative/criminal case attested: {{ ($nomination->qualification_snapshot['clearance_attested'] ?? false) ? 'Yes' : 'No' }}</div>
            <div>No unliquidated cash advances attested: {{ ($nomination->qualification_snapshot['cash_advance_attested'] ?? false) ? 'Yes' : 'No' }}</div>
        </div>
    @endif

    @php($extraFieldsPartial = [
        'STI-PATENTS' => 'rewards.praise.partials.sti-patents',
        'STI-INNOVATIONS' => 'rewards.praise.partials.sti-innovations',
        'PUBLICATION' => 'rewards.praise.partials.publication',
        'COMMUNITY-IMPACT' => 'rewards.praise.partials.community-impact',
    ][$nomination->awardType->code] ?? null)
    @if($extraFieldsPartial)
        @include($extraFieldsPartial)
    @endif

    @if($nomination->awardType->isClassification())
        @include('rewards.praise.partials.classification-result')
    @endif

    @if($nomination->awardType->scoring_mode === 'scored' && $nomination->awardType->criteria->count())
        <table class="criteria">
            <thead>
                <tr><th class="weight-col">Score / Weight</th><th>Criteria</th></tr>
            </thead>
            <tbody>
                @foreach($nomination->awardType->criteria as $criterion)
                    <tr>
                        <td class="weight-col">{{ $criterion->weight }}%<br>{{ $criterionAverages[$criterion->id] ?? '—' }}</td>
                        <td>
                            <strong>{{ $criterion->label }}</strong>
                            @if($criterion->description)<br><em style="font-size:8pt;color:#555;">{{ $criterion->description }}</em>@endif
                            <br><br>{{ $nomination->narrative_fields[$criterion->id] ?? '' }}
                        </td>
                    </tr>
                @endforeach
                <tr class="total-row">
                    <td class="weight-col">{{ $weightedTotal }}</td>
                    <td>Total Score</td>
                </tr>
            </tbody>
        </table>
    @endif

    <p style="margin-top:16px;font-size:9pt;">We attest to all the facts contained herein and authorize the use of these information for publication. We understand that the PRAISE Committee will validate the accuracy of the information contained in this form and we grant our consent to the conduct of background investigation.</p>

    <table class="signatures">
        <tr>
            <td>{{ $nomination->nominee->name ?? '' }}<br>Nominee</td>
            <td>{{ $nomination->nominator->name ?? '' }}<br>Nominator</td>
            <td>PRAISE Committee Chairperson</td>
        </tr>
    </table>

    <p class="footer-code">Generated via Atlas (BugSayMis) — PSHS-CRC Campus Management Information System · Nomination #{{ $nomination->id }} · {{ now()->format('Y-m-d H:i') }}</p>
</body>
</html>
