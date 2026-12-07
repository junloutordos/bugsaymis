<script setup>
import { ref, computed } from 'vue'
import { Head } from '@inertiajs/vue3'
import AdminLayout from '@/Layouts/AdminLayout.vue'
import AppCard from '@/Components/AppCard.vue'
import AppButton from '@/Components/AppButton.vue'
import DigestPreferences from './Partials/DigestPreferences.vue'
import { MoonIcon, LockClosedIcon } from '@heroicons/vue/24/outline'
import axios from 'axios'

const props = defineProps({
  categories: Array,
  dnd: Object,
})

const rows  = ref(props.categories.filter(c => c.key !== 'digest').map(c => ({ ...c })))
const dnd   = ref({ ...props.dnd, quiet_days: [...props.dnd.quiet_days] })
const saving  = ref(false)
const message = ref('')
const error   = ref('')

const days = [
  { v: 1, l: 'Mon' }, { v: 2, l: 'Tue' }, { v: 3, l: 'Wed' }, { v: 4, l: 'Thu' },
  { v: 5, l: 'Fri' }, { v: 6, l: 'Sat' }, { v: 0, l: 'Sun' },
]

function toggleDay(v) {
  const i = dnd.value.quiet_days.indexOf(v)
  i === -1 ? dnd.value.quiet_days.push(v) : dnd.value.quiet_days.splice(i, 1)
}

const untilLabel = computed(() => {
  if (!dnd.value.manual) return ''
  if (!dnd.value.until) return 'until you turn it off'
  return 'until ' + new Date(dnd.value.until).toLocaleString('en-PH', {
    month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit',
  })
})

async function pause(duration) {
  error.value = ''
  try {
    const { data } = await axios.post(route('profile.notifications.pause'), { duration })
    dnd.value = { ...dnd.value, active: data.active, manual: data.manual, until: data.until }
  } catch (e) {
    error.value = 'Could not update Do Not Disturb.'
  }
}

async function save() {
  saving.value = true
  message.value = ''
  error.value = ''
  try {
    const { data } = await axios.put(route('profile.notifications.update'), {
      preferences: rows.value.filter(r => !r.mandatory)
        .map(r => ({ category: r.key, in_app: r.in_app, email: r.email })),
      quiet_enabled: dnd.value.quiet_enabled,
      quiet_start:   dnd.value.quiet_start,
      quiet_end:     dnd.value.quiet_end,
      quiet_days:    dnd.value.quiet_days,
    })
    dnd.value = { ...data.dnd, quiet_days: [...data.dnd.quiet_days] }
    message.value = 'Notification settings saved.'
  } catch (e) {
    error.value = e.response?.data?.message ?? 'Could not save your settings.'
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <Head title="Notification Settings" />
  <AdminLayout title="Notification Settings">
    <div class="mx-auto max-w-3xl space-y-4">

      <AppCard>
        <h3 class="font-heading text-sm font-semibold text-slate-900 mb-1 flex items-center gap-2">
          <MoonIcon class="h-4 w-4 text-indigo-500" />
          Do Not Disturb
          <span v-if="dnd.active" class="rounded-full bg-indigo-50 px-2 py-0.5 text-[11px] font-medium text-indigo-700">On</span>
        </h3>
        <p class="text-xs text-slate-500 mb-4">
          Silences live pop-ups and push alerts. New items still collect in your bell, and email is not affected.
          Emergency and security alerts always come through.
        </p>

        <div class="flex flex-wrap items-center gap-2">
          <template v-if="dnd.manual">
            <span class="text-sm text-slate-700">Paused {{ untilLabel }}.</span>
            <AppButton variant="secondary" size="sm" @click="pause('off')">Turn off</AppButton>
          </template>
          <template v-else>
            <AppButton variant="secondary" size="sm" @click="pause('1h')">1 hour</AppButton>
            <AppButton variant="secondary" size="sm" @click="pause('4h')">4 hours</AppButton>
            <AppButton variant="secondary" size="sm" @click="pause('tomorrow')">Until tomorrow 8 AM</AppButton>
            <AppButton variant="secondary" size="sm" @click="pause('indefinite')">Until I turn it off</AppButton>
          </template>
        </div>

        <div class="mt-5 border-t border-slate-100 pt-4">
          <label class="flex items-center gap-2 text-sm font-medium text-slate-800">
            <input type="checkbox" v-model="dnd.quiet_enabled" class="rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
            Quiet hours
          </label>
          <div v-if="dnd.quiet_enabled" class="mt-3 space-y-3">
            <div class="flex items-center gap-2 text-sm text-slate-600">
              <input type="time" v-model="dnd.quiet_start" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
              <span>to</span>
              <input type="time" v-model="dnd.quiet_end" class="rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500" />
            </div>
            <div class="flex flex-wrap gap-1.5">
              <button v-for="d in days" :key="d.v" type="button" @click="toggleDay(d.v)"
                class="rounded-lg px-2.5 py-1 text-xs font-medium ring-1 transition-colors"
                :class="dnd.quiet_days.includes(d.v) ? 'bg-indigo-600 text-white ring-indigo-600' : 'bg-white text-slate-600 ring-slate-200 hover:bg-slate-50'">
                {{ d.l }}
              </button>
            </div>
            <p class="text-xs text-slate-400">No days selected means every day.</p>
          </div>
        </div>
      </AppCard>

      <AppCard padding="none">
        <div class="grid grid-cols-[1fr_64px_64px] items-center gap-2 px-5 py-3 border-b border-slate-100 text-xs font-semibold text-slate-500 uppercase tracking-wide">
          <span>Notify me about</span>
          <span class="text-center">In-app</span>
          <span class="text-center">Email</span>
        </div>
        <div v-for="r in rows" :key="r.key"
          class="grid grid-cols-[1fr_64px_64px] items-center gap-2 px-5 py-3 border-b border-slate-50 last:border-0">
          <div class="min-w-0">
            <p class="text-sm font-medium text-slate-800 flex items-center gap-1.5">
              {{ r.label }}
              <LockClosedIcon v-if="r.mandatory" class="h-3.5 w-3.5 text-slate-400" title="Always on" />
            </p>
            <p class="text-xs text-slate-500">{{ r.description }}</p>
          </div>
          <div class="flex justify-center">
            <input type="checkbox" v-model="r.in_app" :disabled="r.mandatory"
              class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 disabled:opacity-50" />
          </div>
          <div class="flex justify-center">
            <input type="checkbox" v-model="r.email" :disabled="r.mandatory"
              class="h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500 disabled:opacity-50" />
          </div>
        </div>
      </AppCard>

      <DigestPreferences />

      <div class="flex items-center gap-3">
        <AppButton :loading="saving" @click="save">Save changes</AppButton>
        <span v-if="message" class="text-sm text-emerald-600">{{ message }}</span>
        <span v-if="error" class="text-sm text-red-600">{{ error }}</span>
      </div>
    </div>
  </AdminLayout>
</template>
