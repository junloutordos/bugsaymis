{{--
  Signature space above a printed name on the Class Admission Slip: reserves ~12mm so a pen signature fits when the
  person hasn't signed digitally, and shows their signature image + "Digitally signed" stamp there once they have.

  @param int|null $uid  user id of the person whose name is printed under this space
--}}
@php $__sig = !empty($uid) ? ($sigs[$uid] ?? null) : null; @endphp
@include('partials.signature.signed-image', [
    'image' => $__sig['image'] ?? null,
    'signedAt' => $__sig['signed_at'] ?? null,
    'signed' => $__sig !== null,
    'boxHeight' => '12mm',
    'center' => true,
    'imgHeight' => '11mm',
    'imgWidth' => '26mm',
    'name' => null,
])
