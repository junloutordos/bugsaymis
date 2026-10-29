<script setup>
import { ref, computed, watch } from 'vue'
import axios from 'axios'
import Swal from 'sweetalert2'
import AppButton from '@/Components/AppButton.vue'
import AppTextarea from '@/Components/AppTextarea.vue'
import { XMarkIcon, TrashIcon } from '@heroicons/vue/24/outline'
import { useErrorHandler } from '@/Composables/useErrorHandler'
import { confirmDelete } from '@/Composables/useConfirm.js'

const { showError } = useErrorHandler()

const props = defineProps({
  teacher: { type: Object, default: null },
  sectionId: { type: [Number, String], required: true },
  waivers: { type: Array, default: () => [] },
})
const emit = defineEmits(['close', 'changed'])

// Selected "subjectKey|date" pairs to excuse
const picked = ref(new Set())
const reason = ref('')
const saving = ref(false)

watch(() => props.teacher?.teacher_id, () => { picked.value = new Set(); reason.value = '' })

const missingSubjects = computed(() => (props.teacher?.subjects ?? []).filter(s => s.dates.length))
const myWaivers = computed(() => props.waivers.filter(w => w.teacher_id === props.teacher?.teacher_id))

const fmt = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { weekday: 'short', month: 'long', day: 'numeric' })
const short = d => new Date(d + 'T00:00:00').toLocaleDateString('en-PH', { month: 'short', day: 'numeric' })
const mark = (s, d) => `${s.key}|${d}`

function toggle(s, d) {
  const k = mark(s, d)
  const next = new Set(picked.value)
  next.has(k) ? next.delete(k) : next.add(k)
  picked.value = next
}

function toggleAll(s) {
  const next = new Set(picked.value)
  const all = s.dates.every(d => next.has(mark(s, d)))
  s.dates.forEach(d => (all ? next.delete(mark(s, d)) : next.add(mark(s, d))))
  picked.value = next
}

async function excuse() {
  // One request per subject (a waiver is per teacher + subject + dates).
  const bySubject = {}
  for (const k of picked.value) {
    const [key, date] = k.split('|')
    ;(bySubject[key] ??= []).push(date)
  }
  saving.value = true
  try {
    for (const [key, dates] of Object.entries(bySubject)) {
      const subject = missingSubjects.value.find(s => s.key === key)
      await axios.post(route('homeroom-attendance.monitor.waive'), {
        section_id: Number(props.sectionId), teacher_id: props.teacher.teacher_id,
        subject_id: subject?.subject_id ?? null, dates, reason: reason.value.trim(),
      })
    }
    await Swal.fire({ icon: 'success', title: 'Marked as excused', timer: 1300, showConfirmButton: false })
    emit('changed')
  } catch (err) {
    showError(err, { fallback: 'Could not excuse those dates.' })
  } finally {
    saving.value = false
  }
}

async function restore(w) {
  if (!(await confirmDelete('The excuse will be removed and the teacher counted again for that day.', { title: 'Remove this excuse?', confirmText: 'Remove' }))) return
  try {
    await axios.delete(route('homeroom-attendance.monitor.unwaive', w.id))
    emit('changed')
  } catch (err) {
    showError(err, { fallback: 'Could not remove the excuse.' })
  }
}
</script>

<template>
  <Teleport to="body">
    <Transition enter-active-class="transition duration-200 ease-out" enter-from-class="opacity-0" enter-to-class="opacity-100" leave-active-class="transition duration-150 ease-in" leave-from-class="opacity-100" leave-to-class="opacity-0">
      <div v-if="teacher" class="fixed inset-0 z-50 flex justify-end">
        <div class="absolute inset-0 bg-slate-900/40" @click="$emit('close')"></div>
        <aside class="relative flex h-full w-full max-w-md flex-col bg-white shadow-2xl" role="dialog" :aria-label="`${teacher.name} attendance details`">
          <header class="flex items-start justify-between gap-3 border-b border-slate-100 px-5 py-4">
            <div>
              <h3 class="text-base font-semibold text-slate-800">{{ teacher.name }}</h3>
              <p class="mt-0.5 text-xs text-slate-500">{{ teacher.logged }} logged · {{ teacher.missing }} not logged<template v-if="teacher.waived"> · {{ teacher.waived }} excused</template></p>
            </div>
            <button type="button" class="rounded-lg p-1.5 text-slate-400 hover:bg-slate-100 hover:text-slate-600" aria-label="Close" @click="$emit('close')"><XMarkIcon class="h-5 w-5" /></button>
          </header>

          <div class="flex-1 space-y-6 overflow-y-auto px-5 py-4">
            <section>
              <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Subjects</h4>
              <ul class="mt-2 divide-y divide-slate-100 rounded-xl ring-1 ring-slate-200/70">
                <li v-for="s in teacher.subjects" :key="s.key" class="flex items-center justify-between gap-3 px-3 py-2.5 text-sm">
                  <span class="truncate text-slate-700">{{ s.name }}</span>
                  <span class="shrink-0 text-xs tabular-nums" :class="s.missing ? 'font-semibold text-red-600' : 'text-emerald-600'">
                    {{ s.missing ? `${s.missing} not logged` : 'Up to date' }}
                  </span>
                </li>
              </ul>
            </section>

            <section v-if="missingSubjects.length">
              <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Excuse unlogged meetings</h4>
              <p class="mt-1 text-xs text-slate-500">Pick the dates the teacher was excused (approved leave, cancelled class…). Excused meetings leave the count, reminders and rate, and are listed in the report with your reason.</p>
              <div v-for="s in missingSubjects" :key="s.key" class="mt-3 rounded-xl ring-1 ring-slate-200/70">
                <div class="flex items-center justify-between gap-2 border-b border-slate-100 px-3 py-2">
                  <span class="truncate text-sm font-medium text-slate-700">{{ s.name }}</span>
                  <button type="button" class="text-xs font-medium text-indigo-600 hover:text-indigo-800" @click="toggleAll(s)">Select all</button>
                </div>
                <div class="flex flex-wrap gap-1.5 p-3">
                  <button v-for="d in s.dates" :key="d" type="button" :title="fmt(d)"
                    class="rounded-lg px-2.5 py-1 text-xs font-medium ring-1 transition"
                    :class="picked.has(mark(s, d)) ? 'bg-indigo-600 text-white ring-indigo-600' : 'bg-white text-slate-600 ring-slate-200 hover:ring-slate-300'"
                    @click="toggle(s, d)">{{ short(d) }}</button>
                </div>
              </div>
              <div class="mt-3">
                <AppTextarea v-model="reason" :rows="2" label="Reason" placeholder="e.g. Approved sick leave" />
                <div class="mt-2 flex justify-end">
                  <AppButton size="sm" :loading="saving" :disabled="!picked.size || reason.trim().length < 5" @click="excuse">Excuse {{ picked.size || '' }} meeting{{ picked.size === 1 ? '' : 's' }}</AppButton>
                </div>
              </div>
            </section>

            <section v-if="myWaivers.length">
              <h4 class="text-xs font-semibold uppercase tracking-wide text-slate-500">Excused</h4>
              <ul class="mt-2 space-y-2">
                <li v-for="w in myWaivers" :key="w.id" class="flex items-start justify-between gap-3 rounded-xl bg-sky-50/60 px-3 py-2 ring-1 ring-sky-100">
                  <div class="min-w-0 text-xs">
                    <div class="font-medium text-slate-700">{{ fmt(w.date) }}</div>
                    <div class="text-slate-500">{{ w.reason }} <span class="text-slate-400">· {{ w.by }}</span></div>
                  </div>
                  <button type="button" class="rounded-md p-1 text-slate-400 hover:bg-white hover:text-red-600" title="Remove excuse" @click="restore(w)"><TrashIcon class="h-4 w-4" /></button>
                </li>
              </ul>
            </section>
          </div>
        </aside>
      </div>
    </Transition>
  </Teleport>
</template>
