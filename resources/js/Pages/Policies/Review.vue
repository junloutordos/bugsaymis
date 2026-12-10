<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue'
import { Head, router, useForm, usePage } from '@inertiajs/vue3'
import AppButton from '@/Components/AppButton.vue'
import AppCard from '@/Components/AppCard.vue'
import ChoiceList from '@/Components/Policies/ChoiceList.vue'
import PolicyProse from '@/Components/Policies/PolicyProse.vue'
import NoticeQueueModal from '@/Components/Notices/NoticeQueueModal.vue'
import EmergencyBorderOverlay from '@/Components/Sos/EmergencyBorderOverlay.vue'
import SosFloatingButton from '@/Components/Sos/SosFloatingButton.vue'
import SosMyStatusModal from '@/Components/Sos/SosMyStatusModal.vue'
import SosResponderAlertModal from '@/Components/Sos/SosResponderAlertModal.vue'
import { useLayoutRealtime } from '@/Composables/useLayoutRealtime.js'
import { ArrowRightStartOnRectangleIcon, CalendarDaysIcon, LockClosedIcon } from '@heroicons/vue/24/outline'

const props = defineProps({
  portal: { type: String, required: true },
  documents: { type: Array, required: true },
  choices: { type: Object, required: true },
  mandatory: Boolean,
  deadline: { type: String, default: null },
  readOnly: Boolean,
  minor: Boolean,
})

const page = usePage()
const isStudent = computed(() => props.portal === 'student')
const prefix = computed(() => (isStudent.value ? 'student-portal.policies.' : 'policies.'))

const needsRead = computed(() => props.documents.some((d) => d.action === 'read'))
const needsAgree = computed(() => props.documents.some((d) => d.action === 'agree'))
const noticeDoc = computed(() => props.documents.find((d) => d.action === 'read'))
const termsDoc = computed(() => props.documents.find((d) => d.action === 'agree'))
const updated = computed(() => props.documents.some((d) => d.updated))

const form = useForm({
  version_ids: props.documents.map((d) => d.version_id),
  read: false,
  agree: false,
  choices: Object.fromEntries(props.choices.items.map((i) => [i.purpose, false])),
})
const ready = computed(() => !props.readOnly && (!needsRead.value || form.read) && (!needsAgree.value || form.agree))

const active = ref(0)
const doc = computed(() => props.documents[active.value])
const reader = ref(null)
function show(index) {
  active.value = index
  nextTick(() => reader.value?.scrollTo({ top: 0 }))
}

const submit = () => form.post(route(prefix.value + 'accept'))
const later = () => router.post(route(prefix.value + 'later'))
const signOut = () => router.post(route(isStudent.value ? 'student-portal.logout' : 'logout'))
const fmt = (d) => new Date(d).toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })

// Emergencies are never held back by this screen: raising an SOS and receiving alerts keep working.
const canRespond = computed(() => (page.props.auth?.user?.permissions ?? []).includes('sos.respond'))
const realtime = useLayoutRealtime()
const { hasActiveEmergency, hasActiveSosAlert } = realtime
const notices = ref(null)
const responder = ref(null)
const myStatus = ref(null)

onMounted(() => {
  if (isStudent.value || !page.props.auth?.user?.id) return
  realtime.bind({
    onEmergencyAlert: (payload) => notices.value?.receiveEmergencyAlert(payload),
    onSosAlert: (payload) => responder.value?.receiveNewAlert(payload),
  })
  realtime.start({ userId: page.props.auth.user.id, canRespond: canRespond.value })
  const mine = localStorage.getItem('sos_my_active_alert_id')
  if (mine) myStatus.value?.open(Number(mine))
})
onBeforeUnmount(() => realtime.unbind())

function onSosTriggered(id) {
  localStorage.setItem('sos_my_active_alert_id', String(id))
  myStatus.value?.open(id)
}
</script>

<template>
  <Head title="Before you continue" />
  <div class="min-h-screen bg-slate-50">
    <header class="border-b border-slate-200 bg-white">
      <div class="mx-auto flex h-16 max-w-3xl items-center justify-between gap-3 px-4">
        <div class="flex items-center gap-3">
          <img src="/images/atlas-mark.png?v=2" alt="Atlas" class="h-9 w-9" />
          <div class="leading-tight">
            <p class="text-sm font-semibold text-indigo-900">{{ isStudent ? 'Student Portal' : 'Atlas' }}</p>
            <p class="text-xs text-slate-500">PSHS–CRC</p>
          </div>
        </div>
        <button type="button" class="flex items-center gap-1.5 rounded-lg px-2.5 py-2 text-sm text-slate-500 transition-colors hover:bg-red-50 hover:text-red-600 focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500" @click="signOut">
          <ArrowRightStartOnRectangleIcon class="h-5 w-5" /> Sign out
        </button>
      </div>
    </header>

    <main class="mx-auto max-w-3xl space-y-5 px-4 py-6 pb-28 sm:py-8">
      <section class="relative overflow-hidden rounded-xl bg-white px-5 py-5 shadow-sm ring-1 ring-slate-200/70 sm:px-6 sm:py-6">
        <div class="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-indigo-600 via-indigo-500 to-indigo-100" aria-hidden="true"></div>
        <h1 class="font-heading text-xl font-semibold leading-tight tracking-tight text-slate-900 sm:text-2xl">
          {{ updated ? 'Our policies have changed' : 'Before you continue' }}
        </h1>
        <p class="mt-1.5 text-sm text-slate-500">
          Please read how Atlas handles your information and the rules for using it. This takes a few minutes.
        </p>
        <p class="mt-3 inline-flex items-center gap-1.5 rounded-full px-3 py-1 text-xs font-medium"
          :class="mandatory ? 'bg-indigo-50 text-indigo-700' : 'bg-slate-100 text-slate-600'">
          <component :is="mandatory ? LockClosedIcon : CalendarDaysIcon" class="h-3.5 w-3.5" />
          {{ mandatory ? 'Needed to continue using Atlas' : `Please respond before ${fmt(deadline)}` }}
        </p>
      </section>

      <p v-if="readOnly" class="rounded-xl bg-warning-50 px-4 py-3 text-sm text-warning-700">
        You are viewing this account as someone else. Only the account owner can respond.
      </p>

      <AppCard :padded="false">
        <div v-if="documents.length > 1" class="flex gap-1 border-b border-slate-100 p-1.5" role="tablist">
          <button v-for="(d, i) in documents" :key="d.key" type="button" role="tab" :aria-selected="active === i"
            class="flex-1 rounded-lg px-3 py-2 text-sm font-medium transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-indigo-500"
            :class="active === i ? 'bg-indigo-50 text-indigo-700' : 'text-slate-500 hover:bg-slate-50 hover:text-slate-700'"
            @click="show(i)">
            {{ d.action === 'agree' ? 'Terms of Use' : 'Privacy notice' }}
          </button>
        </div>
        <div ref="reader" class="max-h-[55vh] overflow-y-auto px-5 py-5 sm:px-6" tabindex="0" role="tabpanel" :aria-label="doc.title">
          <h2 class="font-heading text-base font-semibold text-slate-900">{{ doc.title }}</h2>
          <p class="mb-4 mt-0.5 text-xs text-slate-400">Version {{ doc.version }} · {{ fmt(doc.published_at) }}</p>
          <PolicyProse :html="doc.html" />
        </div>
        <div v-if="minor && doc.action === 'read'" class="border-t border-slate-100 px-5 py-3 text-xs text-slate-500 sm:px-6">
          Want the details? <a :href="route('privacy.public')" target="_blank" rel="noopener" class="font-medium text-indigo-600 hover:underline">Read the full privacy notice</a>.
        </div>
      </AppCard>

      <form class="space-y-5" @submit.prevent="submit">
        <AppCard v-if="choices.items.length" title="Optional choices">
          <PolicyProse :html="choices.intro" class="mb-4" />
          <ChoiceList v-model="form.choices" :items="choices.items" :disabled="readOnly" />
        </AppCard>

        <AppCard title="Your response">
          <div class="space-y-3">
            <label v-if="needsRead" class="flex cursor-pointer items-start gap-3 rounded-lg border p-3.5 transition-colors"
              :class="form.read ? 'border-indigo-300 bg-indigo-50/50' : 'border-slate-200 hover:border-slate-300'">
              <input v-model="form.read" type="checkbox" :disabled="readOnly" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
              <span class="text-sm text-slate-700">I have read <strong class="font-semibold">{{ noticeDoc.title }}</strong>.</span>
            </label>
            <label v-if="needsAgree" class="flex cursor-pointer items-start gap-3 rounded-lg border p-3.5 transition-colors"
              :class="form.agree ? 'border-indigo-300 bg-indigo-50/50' : 'border-slate-200 hover:border-slate-300'">
              <input v-model="form.agree" type="checkbox" :disabled="readOnly" class="mt-0.5 h-4 w-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
              <span class="text-sm text-slate-700">I agree to the <strong class="font-semibold">{{ termsDoc.title }}</strong>.</span>
            </label>
          </div>
          <p v-if="Object.keys(form.errors).length" class="mt-3 text-sm text-danger-600" role="alert">{{ Object.values(form.errors)[0] }}</p>
          <div class="mt-5 flex flex-col-reverse gap-2 sm:flex-row sm:items-center sm:justify-end">
            <AppButton v-if="!mandatory" variant="secondary" @click="later">Remind me later</AppButton>
            <AppButton type="submit" :disabled="!ready" :loading="form.processing">Continue to Atlas</AppButton>
          </div>
        </AppCard>
      </form>
    </main>

    <SosFloatingButton :trigger-route="isStudent ? 'student-portal.sos.trigger' : 'sos.trigger'" @triggered="isStudent ? null : onSosTriggered($event)" />
    <template v-if="!isStudent">
      <NoticeQueueModal ref="notices" />
      <EmergencyBorderOverlay :active="hasActiveEmergency" />
      <SosResponderAlertModal v-if="canRespond" ref="responder" />
      <EmergencyBorderOverlay v-if="canRespond" :active="hasActiveSosAlert" />
      <SosMyStatusModal ref="myStatus" />
    </template>
  </div>
</template>
