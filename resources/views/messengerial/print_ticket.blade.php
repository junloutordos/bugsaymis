{{--
  Messengerial Request — one A4 page = PSHS-00-F-RMU-04 (Request for Messengerial Services, top half) +
  PSHS-00-F-RMU-05 (Transmittal Slip, bottom half). The page is printed twice: copy 1 and a duplicate copy.
  Wording and field order follow the official QMS forms (Ver02-Rev0-10/18/20).
--}}
@php
    $campus   = $request->campus ?? 'CARAGA REGION CAMPUS IN BUTUAN CITY';
    $kinds    = is_array($request->messengerial_kinds) ? implode(', ', $request->messengerial_kinds) : ($request->messengerial_kinds ?? '');
    $filed    = $request->created_at?->setTimezone('Asia/Manila');
    $unitLine = trim(($request->unit ?? '') . (filled($requestorPosition ?? null) ? ' / ' . $requestorPosition : ''), ' /');
    $dcName   = $sigs['division_chief']['name'] ?? $divisionChiefName;
    $fmtDate  = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->setTimezone('Asia/Manila')->format('F j, Y') : '';
    $sigCount = count($sigs ?? []);
@endphp
<!doctype html>
<html>
<head>
    <meta charset="utf-8">
    <title>Messengerial Request and Transmittal Slip - Print</title>
    <style>
        @page { size: A4 portrait; margin: 8mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font-family: Arial, Helvetica, sans-serif; font-size: 11px; color: #000; }

        .sheet { width: 194mm; height: 281mm; page-break-after: always; break-after: page; display: flex; flex-direction: column; }
        .sheet:last-child { page-break-after: auto; break-after: auto; }
        .half { height: 140mm; padding: 4mm 12mm 0; position: relative; overflow: hidden; break-inside: avoid; }
        .half + .half { border-top: 1px dashed #666; }

        .head { text-align: center; line-height: 1.35; }
        .head .org { font-weight: bold; font-size: 11px; }
        .head .campus { font-weight: bold; font-size: 11px; }
        .head .title { font-weight: bold; font-size: 12px; margin-top: 10px; letter-spacing: .2px; }

        .refdate { margin: 8px 0 6px auto; width: 48%; line-height: 1.5; }
        .row { display: flex; align-items: flex-end; margin-bottom: 5px; min-height: 17px; }
        .row .lbl { width: 150px; flex: none; }
        .row .val { flex: 1; border-bottom: 1px solid #000; padding: 0 3px 1px; min-height: 16px; }
        .lines .val { min-height: 19px; }
        .note-i { font-style: italic; font-size: 10px; margin: 8px 0 12px; }

        .sigrow { display: flex; justify-content: space-between; gap: 30px; margin-top: 4px; }
        .sigcol { width: 46%; }
        .sigcol .who { margin-bottom: 2px; }
        .sigbox { height: 17mm; display: flex; align-items: flex-end; justify-content: center; }
        .sigline { border-top: 1px solid #000; text-align: center; font-size: 10px; padding-top: 2px; }
        .sigline b { display: block; font-size: 11px; }

        .code { position: absolute; left: 12mm; bottom: 3mm; font-size: 9px; font-weight: bold; }
        .note { font-size: 9.5px; margin-top: 8px; display: flex; gap: 10px; }
        .qr { position: absolute; right: 12mm; bottom: 2mm; display: flex; align-items: center; gap: 6px; font-size: 7px; color: #444; max-width: 70mm; }
        .qr img { width: 15mm; height: 15mm; }
    </style>
</head>

<body onload="window.print()">
@foreach ([1, 2] as $copy)
<div class="sheet">

    {{-- ══ PSHS-00-F-RMU-04 · REQUEST FOR MESSENGERIAL SERVICES ══ --}}
    <div class="half">
        <div class="head">
            <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
            <div class="campus">CAMPUS: {{ $campus }}</div>
            <div class="title">REQUEST FOR MESSENGERIAL SERVICES</div>
        </div>

        <div class="refdate">
            <div>Ref. No.: <b>{{ $request->reference_no ?? '' }}</b></div>
            <div>Date: {{ $filed?->format('F j, Y') }}</div>
        </div>

        <div class="row"><div class="lbl">Name of Requestor:</div><div class="val">{{ $request->requestor ?? '' }}</div></div>
        <div class="row"><div class="lbl">Division/Office/Position:</div><div class="val">{{ $unitLine }}</div></div>
        <div class="row"><div class="lbl">Name of Consignee:</div><div class="val">{{ $request->consignee_name ?? '' }}</div></div>
        <div class="row"><div class="lbl">Contact Number:</div><div class="val">{{ $request->consignee_contact ?? '' }}</div></div>
        <div class="row"><div class="lbl">Date/Time:</div><div class="val">{{ $filed?->format('F j, Y g:i A') }}</div></div>
        <div class="row"><div class="lbl">Package Type*</div><div class="val">{{ $kinds }}</div></div>
        <div class="row lines"><div class="lbl">Contents/Purpose:</div><div class="val">{{ $request->purpose ?? '' }}</div></div>
        <div class="row lines"><div class="lbl"></div><div class="val"></div></div>
        <div class="row lines"><div class="lbl"></div><div class="val"></div></div>

        <div class="note-i">* letter envelope/folder or brown envelope/box-small, medium or large</div>

        <div class="sigrow">
            <div class="sigcol">
                <div class="who">Requested by:</div>
                <div class="sigbox">
                    @include('partials.signature.signed-image', [
                        'image'     => $sigs['submission']['uri'] ?? $requestorSignature,
                        'signed'    => isset($sigs['submission']),
                        'signedAt'  => $sigs['submission']['signed_at'] ?? null,
                        'center'    => true,
                        'imgHeight' => '15mm',
                        'imgWidth'  => '45mm',
                    ])
                </div>
                <div class="sigline"><b>{{ $request->requestor ?? '' }}</b>Signature over printed name</div>
            </div>
            <div class="sigcol">
                <div class="who">Approved by:</div>
                <div class="sigbox">
                    @include('partials.signature.signed-image', [
                        'image'     => $sigs['division_chief']['uri'] ?? null,
                        'signed'    => isset($sigs['division_chief']),
                        'signedAt'  => $sigs['division_chief']['signed_at'] ?? null,
                        'center'    => true,
                        'imgHeight' => '15mm',
                        'imgWidth'  => '45mm',
                    ])
                </div>
                <div class="sigline"><b>{{ $dcName ?? '' }}</b>Division Chief</div>
            </div>
        </div>

        <div class="code">PSHS-00-F-RMU-04-Ver02-Rev0-10/18/20</div>
    </div>

    {{-- ══ PSHS-00-F-RMU-05 · TRANSMITTAL SLIP ══ --}}
    <div class="half">
        <div class="head">
            <div class="org">PHILIPPINE SCIENCE HIGH SCHOOL SYSTEM</div>
            <div class="campus">CAMPUS: {{ $campus }}</div>
            <div class="title">TRANSMITTAL SLIP</div>
        </div>

        <div style="height:8px"></div>
        <div class="row"><div class="lbl">RFSF Reference No.</div><div class="val">{{ $request->rfsf_reference_no ?: ($request->reference_no ?? '') }}</div></div>
        <div class="row"><div class="lbl">Requesting Office/Origin/Unit:</div><div class="val">{{ $request->unit ?? '' }}</div></div>
        <div class="row"><div class="lbl">Delivery Address:</div><div class="val">{{ $request->destination ?? '' }}</div></div>
        <div class="row"><div class="lbl">Type of Document/Parcel:</div><div class="val">{{ $kinds }}</div></div>
        <div class="row"><div class="lbl">Courier Service Provider:</div><div class="val">{{ $request->courier_service_provider ?? '' }}</div></div>
        <div class="row"><div class="lbl">Cost:</div><div class="val">{{ filled($request->courier_cost) ? '₱' . number_format((float) $request->courier_cost, 2) : '' }}</div></div>
        <div class="row"><div class="lbl">Date Received by the Courier:</div><div class="val">{{ $fmtDate($request->date_received_by_courier) }}</div></div>
        <div class="row"><div class="lbl">Date Delivered to Addressee:</div><div class="val">{{ $fmtDate($request->date_delivered) }}</div></div>
        <div class="row"><div class="lbl">Remarks:</div><div class="val">{{ trim(($request->proof_remarks ?? '')) }}</div></div>

        <div class="sigrow" style="margin-top:6px">
            <div class="sigcol">
                <div class="who">Requested by</div>
                <div class="sigbox" style="height:14mm">
                    @include('partials.signature.signed-image', [
                        'image'     => $sigs['submission']['uri'] ?? $requestorSignature,
                        'signed'    => isset($sigs['submission']),
                        'signedAt'  => $sigs['submission']['signed_at'] ?? null,
                        'center'    => true,
                        'imgHeight' => '12mm',
                        'imgWidth'  => '40mm',
                    ])
                </div>
                <div class="sigline"><b>{{ $request->requestor ?? '' }}</b></div>
            </div>
            <div class="sigcol">
                <div class="who">Received by:</div>
                <div class="sigbox" style="height:14mm"></div>
                <div class="sigline">&nbsp;</div>
            </div>
        </div>

        <div class="note"><span>Note:</span><span>"Date Delivered to Addressee" and signature in the "Received by" portions are applicable for hand-carried documents only. For delivery through courier service, photocopy of official receipt shall be attached to this form.</span></div>

        <div class="code">PSHS-00-F-RMU-05-Ver02-Rev0-10/18/20 &nbsp;·&nbsp; {{ $copy === 1 ? 'Copy 1' : 'Duplicate copy' }}</div>
        @if(!empty($qrSvg) && $sigCount > 0)
        <div class="qr">
            <img src="data:image/svg+xml;base64,{{ $qrSvg }}" alt="Verification QR">
            <span><b>Digitally signed document</b> — {{ $sigCount }} signature{{ $sigCount === 1 ? '' : 's' }} on record. Scan to verify.</span>
        </div>
        @endif
    </div>

</div>
@endforeach
</body>
</html>
