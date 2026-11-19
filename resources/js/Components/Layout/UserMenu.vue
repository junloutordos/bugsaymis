<script setup>
import { computed, ref } from 'vue'
import { storageUrl } from '@/Composables/useStorage.js'

const props = defineProps({
  user:     { type: Object, required: true },
  roleName: { type: String, default: 'Guest' },
})

const emit = defineEmits(['open-profile'])

const photoFailed = ref(false)
const photo = computed(() => storageUrl(props.user.profile_picture))
const initials = computed(() =>
  String(props.user.name ?? '?')
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0].toUpperCase())
    .join('') || '?'
)
</script>

<template>
  <button
    type="button"
    class="group flex min-w-0 items-center gap-2.5 rounded-xl px-1.5 py-1 transition-colors hover:bg-slate-100/80 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500 md:px-2"
    aria-haspopup="dialog"
    :aria-label="`Account menu for ${user.name}`"
    @click="emit('open-profile')"
  >
    <img
      v-if="photo && !photoFailed"
      :src="photo"
      alt=""
      @error="photoFailed = true"
      class="h-8 w-8 shrink-0 rounded-full object-cover ring-2 ring-slate-200 transition group-hover:ring-indigo-300"
    />
    <span
      v-else
      class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-indigo-50 text-xs font-semibold text-indigo-700 ring-2 ring-slate-200 transition group-hover:ring-indigo-300"
      aria-hidden="true"
    >{{ initials }}</span>
    <span class="hidden min-w-0 text-left md:block">
      <span class="block truncate text-sm font-medium leading-none text-slate-800">{{ user.name }}</span>
      <span class="mt-0.5 block truncate text-[11px] leading-none text-slate-500">{{ roleName }}</span>
    </span>
  </button>
</template>
