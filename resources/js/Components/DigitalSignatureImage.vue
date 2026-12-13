<script setup>
import DigitalSignatureStamp from '@/Components/DigitalSignatureStamp.vue'

// A drawn signature with its "Digitally signed" label in ONE row: [ image ] [ ✓ label / date ].
// Use it wherever a signature image sits on a printed form line, so the label never drifts away from the
// image. The image keeps whatever size the page's own CSS gives it (e.g. `.x-signature-space img`);
// pass `imgStyle` for inline sizing instead.
defineProps({
  src:        { type: String, default: null },
  signedAt:   { type: String, default: null },
  historical: { type: Boolean, default: false },
  center:     { type: Boolean, default: false },
  imgStyle:   { type: [Object, String], default: null },
})
</script>

<template>
  <span v-if="src || signedAt" class="dsig-image-row" :class="{ 'dsig-image-center': center }">
    <img v-if="src" :src="src" alt="" class="dsig-image theme-light bg-white" :style="imgStyle" />
    <DigitalSignatureStamp v-if="signedAt" :signed-at="signedAt" :historical="historical" small />
  </span>
</template>

<style scoped>
.dsig-image-row {
  display: inline-flex;
  align-items: flex-end;
  gap: 1.5mm;
  max-width: 100%;
}
.dsig-image-center { display: flex; justify-content: center; }
.dsig-image { display: block; object-fit: contain; }
</style>
