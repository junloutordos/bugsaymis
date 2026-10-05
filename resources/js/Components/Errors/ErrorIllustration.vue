<script setup>
import { computed } from 'vue'

const props = defineProps({ code: { type: String, default: 'request_failed' } })

const kind = computed(() => {
  if (['forbidden', 'not_found', 'session_expired', 'too_many_requests', 'network', 'invalid', 'unavailable'].includes(props.code)) return props.code
  return 'plug'
})
</script>

<template>
  <svg viewBox="0 0 160 160" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"
    class="text-indigo-500" role="img" aria-hidden="true">
    <g class="float">
      <circle cx="80" cy="80" r="62" class="fill-indigo-50 stroke-none" />
      <g class="draw">
        <template v-if="kind === 'forbidden'">
          <rect x="52" y="76" width="56" height="44" rx="8" />
          <path d="M64 76V62a16 16 0 0132 0v14" />
          <circle cx="80" cy="98" r="3" />
        </template>
        <template v-else-if="kind === 'not_found'">
          <circle cx="80" cy="80" r="34" />
          <path d="M66 94l8-20 20-8-8 20z" />
        </template>
        <template v-else-if="kind === 'session_expired'">
          <path d="M62 52h36M62 108h36M66 52c0 20 28 20 28 28s-28 8-28 28M94 52c0 20-28 20-28 28" />
        </template>
        <template v-else-if="kind === 'too_many_requests'">
          <path d="M44 104a36 36 0 1172 0" />
          <path d="M80 104l22-26" />
          <circle cx="80" cy="104" r="3" />
        </template>
        <template v-else-if="kind === 'network'">
          <path d="M48 76a46 46 0 0164 0" />
          <path d="M60 90a30 30 0 0140 0" />
          <circle cx="80" cy="106" r="3" />
          <path d="M52 58l56 52" />
        </template>
        <template v-else-if="kind === 'invalid'">
          <rect x="56" y="44" width="48" height="72" rx="8" />
          <path d="M80 66v22" />
          <circle cx="80" cy="100" r="2" />
        </template>
        <template v-else-if="kind === 'unavailable'">
          <path d="M70 48v20M90 48v20M62 68h36v14a18 18 0 01-36 0zM80 100v16" />
          <path d="M104 52l-12 12" />
        </template>
        <template v-else>
          <path d="M70 48v20M90 48v20M62 68h36v14a18 18 0 01-36 0zM80 100v16" />
        </template>
      </g>
    </g>
  </svg>
</template>

<style scoped>
.draw :is(path, rect, circle) { stroke-dasharray: 220; stroke-dashoffset: 220; animation: err-draw 900ms ease-out forwards; }
.float { animation: err-float 4s ease-in-out infinite; transform-box: fill-box; transform-origin: center; }
@keyframes err-draw { to { stroke-dashoffset: 0; } }
@keyframes err-float { 50% { transform: translateY(-4px); } }
@media (prefers-reduced-motion: reduce) {
  .draw :is(path, rect, circle) { animation: none; stroke-dashoffset: 0; }
  .float { animation: none; }
}
</style>
