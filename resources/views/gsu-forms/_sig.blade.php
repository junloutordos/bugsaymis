{{-- Signature image + digital-signature stamp in one row, bottom-aligned so it sits on the rule below it. --}}
@include('partials.signature.signed-image', [
    'image'      => $signer['uri'] ?? null,
    'signedAt'   => $signer['signed_at'] ?? null,
    'historical' => $signer['historical'] ?? false,
    'center'     => true,
    'boxHeight'  => ($h ?? 36) . 'pt',
    'imgHeight'  => ($h ?? 36) . 'pt',
    'imgWidth'   => '130pt',
])
