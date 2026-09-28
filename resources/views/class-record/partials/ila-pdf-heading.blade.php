<div class="ila-heading">
  <h1><b>Independent Learning Activities Monitoring Report</b></h1>
  <table class="ila-meta">
    <tr>
      <td><strong>Subject:</strong> {{ $classRecord->subject_name }}</td>
      <td><strong>Section:</strong> {{ $classRecord->year_level_section }}</td>
      <td><strong>Quarter:</strong> {{ $qLabel }} Quarter</td>
      <td><strong>School Year:</strong> {{ $classRecord->school_year }}</td>
    </tr>
  </table>
</div>

<p class="ila-legend">
  <span class="ila-mark ila-mark-c" style="background:#d1fae5;">C</span> Compliant
  &nbsp;&nbsp;
  <span class="ila-mark ila-mark-nc" style="background:#fee2e2;">NC</span> Non-Compliant
  &nbsp;&nbsp;
  <span class="ila-mark ila-mark-none" style="background:#f1f5f9;">&mdash;</span> No record
</p>
