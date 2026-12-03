<style>
    body { font-family: Arial, Helvetica, sans-serif; color: #111; font-size: 11.5pt; }
    .page { padding: 0 20mm; }
    .logo { height: 26mm; margin-bottom: 3mm; }
    h1 { font-size: 17pt; margin: 0 0 4mm; }
    .name { font-size: 17pt; font-weight: bold; margin-top: 6mm; }
    .grade { font-weight: bold; margin-bottom: 6mm; }
    p { margin: 0 0 4mm; text-align: justify; line-height: 1.35; }
    .sig { margin-top: 3mm; }
    .sig-space { height: 13mm; }
    .sig-space img { max-height: 13mm; max-width: 55mm; }
</style>
<div class="page">
    <img class="logo" src="{{ public_path('images/alp-logo.png') }}" alt="ALP">
    <h1>CERTIFICATE OF COMPLETION</h1>
    <p>This certificate is proudly presented to</p>
    <div class="name">{{ $data['student_name'] }}</div>
    <div class="grade">{{ $data['grade_section'] }}</div>

    <p>For having satisfactorily completed the prescribed requirements and standards of the Alternative Learning Program through active participation, demonstrated commitment, and fulfillment of the learning activities and competencies of {{ $data['club'] }} during School Year {{ $data['school_year'] }}.</p>
    <p>This certification recognizes the student's successful engagement in the program's developmental activities aimed at cultivating individual interests, practical skills, collaboration, responsibility, and service.</p>
    @if($certificate->given_on)
        <p>Given this {{ $certificate->given_on->format('jS') }} day of {{ $certificate->given_on->format('F Y') }}, at Philippine Science High School-Caraga Region Campus in Butuan City.</p>
    @else
        <p>Given this ____ day of ______________, at Philippine Science High School-Caraga Region Campus in Butuan City.</p>
    @endif

    @foreach([
        ['adviser', $data['adviser_name'], 'ALP Adviser, '.$data['club']],
        ['coordinator', $data['coordinator_name'], 'Coordinator, Alternative Learning Program'],
        ['cid', $data['cid_chief_name'], 'Chief, Curriculum and Instruction Division'],
    ] as [$stage, $name, $role])
        <div class="sig">
            <div class="sig-space">@if($images[$stage] ?? null)<img src="{{ $images[$stage] }}" alt="">@else&nbsp;@endif</div>
            <strong>{{ mb_strtoupper((string) $name) }}</strong><br>{{ $role }}
        </div>
    @endforeach

    <p style="margin-top: 7mm; font-size: 10pt; text-align: left">Issued pursuant to BOT Resolution No. 2025-06-163.<br>Certificate No.: <strong>{{ $certificate->certificate_no }}</strong></p>
</div>
