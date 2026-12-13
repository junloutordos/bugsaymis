<script setup>
import { computed } from 'vue'
import { AcademicCapIcon, UserIcon, UsersIcon } from '@heroicons/vue/24/outline'
import LiveAvatar from './LiveAvatar.vue'
import { ringPositions, visibleAvatars } from '@/Utils/liveAccessLayout'

const props = defineProps({
  place: { type: Object, required: true },
  selected: { type: Boolean, default: false },
  maxAvatars: { type: Number, default: 4 },
})
defineEmits(['select-place', 'select-person', 'open-list'])

const avatars = computed(() => visibleAvatars(props.place.people ?? [], props.maxAvatars))
const slots = computed(() => ringPositions(avatars.value.shown.length + (avatars.value.more ? 1 : 0), 34))
// The label sits just under whatever is lowest: the marker itself, or its avatars.
const labelTop = computed(() => (avatars.value.shown.length ? Math.max(14, ...slots.value.map((s) => s.y + 16)) : 14) + 4)
const learners = computed(() => props.place.students + props.place.parents)
const summary = computed(() => `${props.place.label}${props.place.approximate ? ' (approximate)' : ''}: ${props.place.shown} on Atlas`)
const at = (i) => ({ transform: `translate(calc(-50% + ${slots.value[i].x}px), calc(-50% + ${slots.value[i].y}px))` })
</script>

<template>
  <div class="relative">
    <span v-if="place.shown" class="pointer-events-none absolute left-0 top-0 h-7 w-7 -translate-x-1/2 -translate-y-1/2 rounded-full bg-indigo-500 opacity-30 motion-safe:animate-ping" />
    <button
      type="button" :title="summary" :aria-label="summary" :aria-pressed="selected"
      class="absolute left-0 top-0 flex h-7 min-w-7 -translate-x-1/2 -translate-y-1/2 items-center justify-center gap-1 rounded-full px-1.5 text-[11px] font-semibold tabular-nums shadow focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
      :class="selected ? 'bg-slate-900 text-white' : 'bg-indigo-600 text-white'"
      @click="$emit('select-place', place.key)"
    >
      <AcademicCapIcon v-if="place.campus" class="h-3.5 w-3.5" />
      {{ place.shown }}
    </button>

    <button
      v-for="(person, i) in avatars.shown" :key="person.id" type="button"
      class="absolute left-0 top-0 rounded-full focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
      :style="at(i)" :title="person.name" :aria-label="person.name" @click="$emit('select-person', { person, place })"
    >
      <LiveAvatar :person="person" />
    </button>
    <button
      v-if="avatars.more" type="button"
      class="absolute left-0 top-0 flex h-8 w-8 items-center justify-center rounded-full bg-white text-[11px] font-semibold text-slate-700 shadow ring-1 ring-slate-200"
      :style="at(avatars.shown.length)" :aria-label="`Show all ${place.people.length} people at ${place.label}`" @click="$emit('open-list', place)"
    >+{{ avatars.more }}</button>

    <!-- Without names (no usage permission) staff appear as one person icon; students and parents are always a group. -->
    <div class="pointer-events-none absolute left-0 flex -translate-x-1/2 flex-col items-center gap-0.5" :style="{ top: `${labelTop}px` }">
      <span v-if="!avatars.shown.length && place.staff" class="flex items-center gap-1 whitespace-nowrap rounded-full bg-white px-1.5 py-0.5 text-[10px] font-medium text-slate-600 shadow ring-1 ring-slate-200">
        <UserIcon class="h-3 w-3" /> {{ place.staff }} staff
      </span>
      <span v-if="learners" class="flex items-center gap-1 whitespace-nowrap rounded-full bg-white px-1.5 py-0.5 text-[10px] font-medium text-slate-600 shadow ring-1 ring-slate-200">
        <UsersIcon class="h-3 w-3" /> {{ learners }} {{ place.parents && !place.students ? 'parents' : place.parents ? 'students & parents' : 'students' }}
      </span>
      <span class="whitespace-nowrap rounded bg-white/90 px-1 text-[10px] font-semibold text-slate-700">{{ place.campus ? 'Campus' : place.label.split(',')[0] }}</span>
    </div>
  </div>
</template>
