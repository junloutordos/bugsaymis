{{-- N blank body-text lines. Params: $lines (int) --}}
@for($i = 0; $i < ($lines ?? 1); $i++)<div class="blank-line">&nbsp;</div>@endfor
