{{--
    Shared centered header block for every official ALP QMS form.
    Params: $title (string), $periodLine (string), $extraLines (array<string>, optional),
    $grid (bool, optional) — single-spaced lines at body size with no margins, for the
    letters whose official layout is annotated on a line grid (DSA-24, DSA-26).
--}}
<div class="form-header{{ !empty($grid) ? ' grid' : '' }}">
    <div class="system">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
    <div class="campus">CAMPUS: CARAGA REGION CAMPUS</div>
    <div class="program-line">ALTERNATIVE LEARNING PROGRAM (ALP)</div>
    @if(!empty($grid))<div class="title-line">{{ $title }}</div>@else<h1>{{ $title }}</h1>@endif
    @if(!empty($periodLine))<div class="period-line">{{ $periodLine }}</div>@endif
    @foreach($extraLines ?? [] as $line)<div class="extra-line">{{ $line }}</div>@endforeach
</div>
