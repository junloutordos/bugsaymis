<script setup>
import { ref, onBeforeUnmount } from 'vue'

const props = defineProps({
  src: { type: String, required: true },
  durationMs: { type: Number, default: 0 },
  format: { type: String, default: null },
})
const emit = defineEmits(['time'])

const el = ref(null)

// Legacy raw MediaRecorder WebM has no duration/cues, so browsers report Infinity until the end is reached (m4a does not).
// Seeking to a huge time makes the browser scan to the end and learn the real duration; then reset.
function fixDuration() {
  const a = el.value
  if (!a || props.format === 'm4a' || a.duration !== Infinity) return
  const restore = () => { a.removeEventListener('timeupdate', restore); a.currentTime = 0 }
  a.addEventListener('timeupdate', restore)
  a.currentTime = 1e101
}

function seek(ms) {
  if (!el.value) return
  el.value.currentTime = ms / 1000
  el.value.play().catch(() => {})
}

function onTime() { emit('time', Math.round((el.value?.currentTime || 0) * 1000)) }

onBeforeUnmount(() => el.value?.pause())
defineExpose({ seek })
</script>

<template>
  <audio ref="el" :src="src" controls preload="metadata" class="w-full" @loadedmetadata="fixDuration" @timeupdate="onTime" />
</template>
