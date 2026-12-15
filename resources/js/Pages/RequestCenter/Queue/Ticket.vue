<!-- The client's live ticket. Polls every few seconds and turns green, with sound, at their turn. -->
<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { Head, router } from '@inertiajs/vue3'
import axios from 'axios'
import AppButton from '@/Components/AppButton.vue'
import QueueShell from '../Components/QueueShell.vue'
import { armSound, chime, soundArmed } from '../Components/queueAlert'

const props = defineProps({ token: String, initial: Object, pushKey: String })

const t = ref(props.initial)
const misses = ref(0)
const armed = ref(false)
const leaving = ref(false)
const alerts = ref('off') // off | on | blocked | ios
const serving = computed(() => t.value.status === 'serving')
const waiting = computed(() => t.value.status === 'waiting')
const near = computed(() => waiting.value && t.value.ahead <= 1)
const live = computed(() => serving.value || waiting.value)

const ios = typeof navigator !== 'undefined' && /iphone|ipad|ipod/i.test(navigator.userAgent)
const standalone = typeof window !== 'undefined' && (window.navigator.standalone || window.matchMedia?.('(display-mode: standalone)').matches)
const canPush = typeof window !== 'undefined' && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window

let timer
let lock
let repeats = []
let lastCall = null

function alertTurn() {
  repeats.forEach(clearTimeout)
  chime()
  repeats = [4000, 8000].map((ms) => setTimeout(() => { if (serving.value && !t.value.acknowledged) chime() }, ms))
}

function react() {
  if (serving.value && t.value.called_at !== lastCall) {
    lastCall = t.value.called_at
    alertTurn()
  }
  document.title = serving.value ? `Your turn: ${t.value.code}` : t.value.code
}

async function refresh() {
  try {
    const next = (await axios.get(route('request-center.line.data', props.token))).data
    if (!next?.code) throw new Error('not ticket data')
    t.value = next
    misses.value = 0
    react()
  } catch {
    misses.value++
  }
  armed.value = soundArmed()
  if (!live.value) stop()
}

const stop = () => { clearInterval(timer); lock?.release?.(); lock = null }

async function stayAwake() {
  if (document.visibilityState !== 'visible' || !live.value) return
  try { lock = await navigator.wakeLock?.request('screen') } catch { /* not supported or refused */ }
}

const onVisible = () => { if (document.visibilityState === 'visible') { stayAwake(); refresh() } }
const unlock = () => { armSound(); setTimeout(() => { armed.value = soundArmed() }, 100) }

async function notifyMe() {
  if (ios && !standalone) { alerts.value = 'ios'; return }
  try {
    if (await Notification.requestPermission() !== 'granted') { alerts.value = 'blocked'; return }
    const registration = await navigator.serviceWorker.register('/atlas-sw.js')
    await navigator.serviceWorker.ready
    const padded = (props.pushKey + '='.repeat((4 - (props.pushKey.length % 4)) % 4)).replace(/-/g, '+').replace(/_/g, '/')
    const key = Uint8Array.from(atob(padded), (c) => c.charCodeAt(0))
    const subscription = await registration.pushManager.getSubscription()
      ?? await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: key })
    await axios.post(route('request-center.line.notify', props.token), subscription.toJSON())
    alerts.value = 'on'
  } catch {
    alerts.value = 'blocked'
  }
}

const send = (name) => router.post(route(`request-center.line.${name}`, props.token), {}, { preserveState: true, preserveScroll: true, onFinish: refresh })

onMounted(() => {
  armed.value = soundArmed()
  react()
  if (live.value) {
    timer = setInterval(refresh, 4000)
    stayAwake()
  }
  document.addEventListener('visibilitychange', onVisible)
  document.addEventListener('click', unlock)
})
onUnmounted(() => {
  stop()
  repeats.forEach(clearTimeout)
  document.removeEventListener('visibilitychange', onVisible)
  document.removeEventListener('click', unlock)
})
</script>

<template>
  <Head :title="t.code">
    <link rel="manifest" :href="route('request-center.line.manifest', token)" />
  </Head>

  <!-- Your turn: the whole screen. -->
  <div v-if="serving" class="rc-go flex min-h-screen flex-col items-center px-6 py-8 text-center text-white" role="alert">
    <p class="text-sm font-bold">Registrar Queue</p>
    <div class="rc-halo mt-10 flex h-64 w-64 flex-col items-center justify-center rounded-full">
      <p class="font-semibold">Your turn</p>
      <p class="text-6xl font-extrabold tabular-nums">{{ t.code }}</p>
    </div>
    <p class="mt-10">Please go to</p>
    <p class="text-4xl font-extrabold">{{ t.window }}</p>
    <p class="mt-1 text-sm">{{ t.line }}. Have your ID ready.</p>
    <div class="mt-auto w-full max-w-sm pt-6">
      <p v-if="t.acknowledged" class="font-semibold">The office knows you are coming.</p>
      <button v-else type="button" class="rc-onway w-full rounded-xl py-4 text-base font-bold focus:outline-none focus-visible:ring-4 focus-visible:ring-emerald-200" @click="send('ack')">I am on my way</button>
    </div>
  </div>

  <QueueShell v-else>
    <p v-if="misses >= 3" class="rounded-xl border border-warning-100 bg-warning-50 px-4 py-3 text-sm text-warning-700" role="status">Reconnecting. What you see may be old. Check your internet, or watch the screen.</p>

    <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white text-center">
      <div class="px-4 py-6">
        <p class="text-xs text-slate-500">Your number for {{ t.line }}</p>
        <p :class="['text-7xl font-extrabold tracking-tight tabular-nums', t.status === 'no_show' ? 'text-danger-600' : 'text-slate-900']">{{ t.code }}</p>
        <div v-if="waiting" class="mt-3 flex justify-center gap-1.5" aria-hidden="true">
          <span v-for="n in Math.min(t.ahead, 8)" :key="n" class="h-2 w-2 rounded-full bg-slate-300" />
          <span class="h-2 w-6 rounded-full bg-indigo-600" />
        </div>
        <p v-if="t.priority" class="mt-2 text-xs font-semibold text-warning-700">Priority lane</p>
      </div>
      <div v-if="waiting" :class="['grid border-t-2 border-dashed border-slate-200', t.minutes === null ? 'grid-cols-1' : 'grid-cols-2']" aria-live="polite">
        <div class="py-4"><p class="text-2xl font-bold tabular-nums text-slate-900">{{ t.ahead }}</p><p class="text-xs text-slate-500">ahead of you</p></div>
        <div v-if="t.minutes !== null" class="py-4"><p class="text-2xl font-bold tabular-nums text-slate-900">{{ t.minutes }}</p><p class="text-xs text-slate-500">about, minutes</p></div>
      </div>
    </div>

    <template v-if="waiting">
      <p v-if="t.priority_requested" class="rounded-xl border border-warning-100 bg-warning-50 px-4 py-3 text-sm text-warning-700">Priority asked. Show yourself to the window staff so they can confirm it.</p>
      <p v-if="t.moved" class="rounded-xl bg-indigo-50 px-4 py-3 text-sm">You were sent to the <strong>{{ t.line }}</strong> line. Your number stays the same.</p>
      <p class="flex items-center justify-center gap-2 text-xs text-slate-500">
        <span class="h-2 w-2 rounded-full bg-success-500" />Updating live<template v-if="t.now_serving">. Now serving {{ t.now_serving }}</template>.
      </p>
      <div v-if="near" class="rounded-xl border border-warning-100 bg-warning-50 px-4 py-3 text-sm text-warning-700">
        <p class="font-semibold">Almost your turn.</p><p>Please stay near the {{ t.line }} windows.</p>
      </div>
      <div v-else class="rounded-xl bg-indigo-50 px-4 py-3 text-sm">
        <p class="font-semibold text-slate-900">Keep this page open.</p><p>It turns green and sounds when it is your turn.</p>
      </div>
      <button v-if="!armed" type="button" class="rounded-xl border border-slate-200 bg-white px-4 py-3 text-sm font-semibold text-slate-700">Tap here to turn on the sound</button>

      <div class="mt-auto space-y-2 pt-4">
        <p v-if="alerts === 'on'" class="text-center text-sm font-semibold text-success-700">We will notify you, even with the screen off.</p>
        <AppButton v-else-if="pushKey && (canPush || ios)" variant="secondary" size="lg" block @click="notifyMe">Notify me if my screen is off</AppButton>
        <p v-if="alerts === 'ios'" class="text-center text-xs text-slate-600">On iPhone, tap Share, then Add to Home Screen, open Atlas from there and tap this button again.</p>
        <p v-if="alerts === 'blocked'" class="text-center text-xs text-slate-600">Notifications are blocked on this phone. Keep this page open instead.</p>
        <AppButton v-if="!leaving" variant="ghost" block @click="leaving = true">Leave the line</AppButton>
        <div v-else class="grid grid-cols-2 gap-2">
          <AppButton variant="danger" block @click="send('leave')">Yes, leave</AppButton>
          <AppButton variant="secondary" block @click="leaving = false">Stay</AppButton>
        </div>
      </div>
    </template>

    <div v-else class="rounded-2xl border border-slate-200 bg-white p-5 text-center text-sm">
      <template v-if="t.status === 'done'">
        <p class="text-base font-semibold text-slate-900">You are done. Thank you.</p>
        <template v-if="t.can_rate">
          <p class="mb-3 mt-1 text-slate-500">How was our service? It takes about a minute.</p>
          <AppButton as="link" block :href="route('request-center.line.survey', token)">Rate our service</AppButton>
        </template>
        <p v-else-if="t.rated" class="mt-1 text-slate-500">We have your rating.</p>
      </template>
      <template v-else-if="t.status === 'no_show'">
        <p class="text-base font-semibold text-slate-900">You were called<template v-if="t.window"> to {{ t.window }}</template>.</p>
        <p class="mt-1 text-slate-500">Go to the window and show this screen, or scan the code on the screen for a new number.</p>
      </template>
      <template v-else-if="t.status === 'left'"><p class="text-base font-semibold text-slate-900">You left the line.</p><p class="mt-1 text-slate-500">Scan the code on the screen if you want a new number.</p></template>
      <template v-else><p class="text-base font-semibold text-slate-900">This number has expired.</p><p class="mt-1 text-slate-500">Numbers are for one day only.</p></template>
    </div>
  </QueueShell>
</template>

<style scoped>
.rc-onway { background: #fff; color: #065f46; }
.rc-go { background: radial-gradient(120% 80% at 50% 25%, #10b981 0%, #047857 60%, #065f46 100%); }
.rc-halo { background: rgba(255, 255, 255, 0.12); box-shadow: 0 0 0 14px rgba(255, 255, 255, 0.08), 0 0 0 30px rgba(255, 255, 255, 0.05), 0 0 80px 20px rgba(110, 231, 183, 0.65); }
@media (prefers-reduced-motion: no-preference) {
  .rc-halo { animation: rc-pulse 1.8s ease-in-out infinite; }
}
@keyframes rc-pulse { 50% { transform: scale(1.04); } }
</style>
