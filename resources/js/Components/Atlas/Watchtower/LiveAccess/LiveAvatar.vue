<script setup>
import { computed, ref, watch } from 'vue'
import { ComputerDesktopIcon, DevicePhoneMobileIcon, DeviceTabletIcon, QuestionMarkCircleIcon } from '@heroicons/vue/24/outline'
import { storageUrl } from '@/Composables/useStorage'

const props = defineProps({
  person: { type: Object, required: true },
  size: { type: String, default: 'sm' }, // sm | lg
})

const broken = ref(false)
const src = computed(() => storageUrl(props.person.photo))
watch(src, () => { broken.value = false })

const icons = { desktop: ComputerDesktopIcon, phone: DevicePhoneMobileIcon, tablet: DeviceTabletIcon }
const devices = computed(() => [...new Set((props.person.devices ?? []).map((d) => d.device))].slice(0, 2))
</script>

<template>
  <span class="relative inline-flex shrink-0">
    <span
      class="flex items-center justify-center overflow-hidden rounded-full bg-indigo-100 font-semibold text-indigo-700 ring-2"
      :class="[size === 'lg' ? 'h-12 w-12 text-base' : 'h-8 w-8 text-[11px]', person.state === 'active' ? 'ring-emerald-500' : 'ring-amber-500']"
    >
      <img v-if="src && !broken" :src="src" alt="" class="h-full w-full object-cover" @error="broken = true" />
      <template v-else>{{ person.initials }}</template>
    </span>
    <span class="absolute -bottom-1 -right-1 flex gap-px">
      <span v-for="d in devices" :key="d" class="flex h-3.5 w-3.5 items-center justify-center rounded-full bg-white text-slate-600 shadow ring-1 ring-slate-200">
        <component :is="icons[d] ?? QuestionMarkCircleIcon" class="h-2.5 w-2.5" />
      </span>
    </span>
  </span>
</template>
