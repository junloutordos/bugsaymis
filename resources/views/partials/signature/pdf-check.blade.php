{{-- "Check a PDF file" for the QR verification pages. $ref: PdfCheckController::refFor(signable type, id). --}}
<div class="card" id="pdf-check" data-ref="{{ $ref }}" data-url="{{ route('verify.pdf-check') }}">
  <div class="label">Check a PDF file</div>
  <div class="heading">Is the PDF in your hand the official copy?</div>
  <p class="muted" style="margin-top:6px">Choose the PDF file you received. Atlas compares it, byte for byte, with the files it has issued for this document. A single changed word makes it fail. Printed or scanned paper cannot be checked this way: compare it with a fresh download from Atlas.</p>
  <input type="file" id="pdf-check-file" accept="application/pdf,.pdf" style="display:block;margin-top:12px;max-width:100%">
  <div id="pdf-check-result" role="status" aria-live="polite" style="margin-top:12px"></div>
</div>
<script>
(function () {
  var box = document.getElementById('pdf-check');
  if (!box) return;
  var input = document.getElementById('pdf-check-file');
  var out = document.getElementById('pdf-check-result');
  var MAX = 15 * 1024 * 1024;

  function show(kind, html) {
    var colors = { ok: ['#E7F6EE', '#047857'], bad: ['#FDECEC', '#B91C1C'], warn: ['#FEF5E1', '#92400E'] }[kind];
    out.innerHTML = '<div style="background:' + colors[0] + ';color:' + colors[1] + ';border-radius:10px;padding:12px 14px;font-weight:600"></div>';
    out.firstChild.innerHTML = html;
  }

  input.addEventListener('change', function () {
    var file = input.files[0];
    out.innerHTML = '';
    if (!file) return;
    if (file.size > MAX) { show('warn', 'That file is too large to check (15 MB limit).'); return; }
    show('warn', 'Checking…');
    var reader = new FileReader();
    reader.onerror = function () { show('warn', 'That file could not be read.'); };
    reader.onload = function () {
      fetch(box.dataset.url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body: JSON.stringify({ ref: box.dataset.ref, pdf_base64: reader.result })
      }).then(function (r) { return r.json().then(function (d) { return { ok: r.ok, d: d }; }); })
        .then(function (res) {
          if (!res.ok) { show('warn', (res.d && res.d.message) || 'The file could not be checked. Try again.'); return; }
          var d = res.d;
          if (d.state === 'official') {
            show('ok', '✓ Official copy. This exact file was issued by Atlas on ' + d.issued_at + '.' +
              (d.older_than_latest_signature ? '<div style="font-weight:400;margin-top:6px">It was issued before the latest signature was added. Download the current copy to see every signature.</div>' : ''));
          } else if (d.state === 'official_other_document') {
            show('warn', '! This is an official Atlas file, but it was issued for a different document than the one on this page.');
          } else if (d.state === 'unreadable') {
            show('warn', 'Please choose a PDF file.');
          } else {
            show('bad', '✕ Not an official copy. This file does not match any PDF Atlas has issued for this document.' +
              '<div style="font-weight:400;margin-top:6px">' + (d.document_has_records === false
                ? 'Atlas has no recorded copy of this document yet, so this may be an older copy issued before copies were recorded (9 Dec 2026), or it may have been changed. Download a fresh copy from Atlas and compare.'
                : 'It may have been edited, or re-saved or printed to PDF by another program. Download a fresh copy from Atlas and compare.') + '</div>');
          }
        })
        .catch(function () { show('warn', 'The file could not be checked. Check your connection and try again.'); });
    };
    reader.readAsDataURL(file);
  });
})();
</script>
