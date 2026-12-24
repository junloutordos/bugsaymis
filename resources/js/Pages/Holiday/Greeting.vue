<script setup>
/*
 * Holiday break greeting (System Settings > Holiday break). Stands in for the signed-in pages until the break ends.
 * Light mode is the white design, dark mode the evergreen one; each has its own layout and artwork in public/images/holiday.
 * No layout on purpose, but emergencies are never held back: raising an SOS and receiving alerts keep working here.
 */
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { Head, router, usePage } from '@inertiajs/vue3'
import NoticeQueueModal from '@/Components/Notices/NoticeQueueModal.vue'
import EmergencyBorderOverlay from '@/Components/Sos/EmergencyBorderOverlay.vue'
import SosFloatingButton from '@/Components/Sos/SosFloatingButton.vue'
import SosMyStatusModal from '@/Components/Sos/SosMyStatusModal.vue'
import SosResponderAlertModal from '@/Components/Sos/SosResponderAlertModal.vue'
import { useLayoutRealtime } from '@/Composables/useLayoutRealtime.js'
import { countdownParts } from '@/Utils/holidayCountdown.mjs'

const props = defineProps({
  portal: { type: String, required: true },
  name: { type: String, default: '' },
  message: { type: String, required: true },
  endsAt: { type: String, required: true },
  canSkip: { type: Boolean, default: false },
})

const page = usePage()
const isStudent = computed(() => props.portal === 'student')

const dark = ref(document.documentElement.classList.contains('dark'))
const onTheme = (e) => { dark.value = e.detail.dark }

const end = new Date(props.endsAt)
const midnight = end.getHours() === 0 && end.getMinutes() === 0
const opensOn = end.toLocaleDateString('en-PH', { weekday: 'long', month: 'long', day: 'numeric' })
  + (midnight ? '' : `, ${end.toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })}`)

const now = ref(Date.now())
const parts = computed(() => countdownParts(end.getTime() - now.value))

// The server decides when the break is over, so reopening asks it: at the end time (spread over a minute so everyone
// does not reload at once), and when someone comes back to a tab left open, in case the break was ended early.
let timer = null
let reopening = null
const reopen = () => window.location.reload()
function tick() {
  now.value = Date.now()
  if (now.value >= end.getTime() && !reopening) reopening = setTimeout(reopen, 5000 + Math.random() * 55000)
}
let hiddenAt = null
function onVisibility() {
  if (document.hidden) hiddenAt = Date.now()
  else if (hiddenAt && Date.now() - hiddenAt > 300000) reopen()
}

const sending = ref(false)
const post = (name) => router.post(route(name), {}, {
  onStart: () => { sending.value = true },
  onFinish: () => { sending.value = false },
})
const signOut = () => post(isStudent.value ? 'student-portal.logout' : 'logout')

const canRespond = computed(() => (page.props.auth?.user?.permissions ?? []).includes('sos.respond'))
const realtime = useLayoutRealtime()
const { hasActiveEmergency, hasActiveSosAlert } = realtime
const notices = ref(null)
const responder = ref(null)
const myStatus = ref(null)
const sos = ref(null)

function onSosTriggered(id) {
  localStorage.setItem('sos_my_active_alert_id', String(id))
  myStatus.value?.open(id)
}

onMounted(() => {
  window.addEventListener('atlas:theme', onTheme)
  document.addEventListener('visibilitychange', onVisibility)
  timer = setInterval(tick, 1000)
  if (isStudent.value || !page.props.auth?.user?.id) return
  realtime.bind({
    onEmergencyAlert: (payload) => notices.value?.receiveEmergencyAlert(payload),
    onSosAlert: (payload) => responder.value?.receiveNewAlert(payload),
  })
  realtime.start({ userId: page.props.auth.user.id, canRespond: canRespond.value })
  const mine = localStorage.getItem('sos_my_active_alert_id')
  if (mine) myStatus.value?.open(Number(mine))
})
onBeforeUnmount(() => {
  window.removeEventListener('atlas:theme', onTheme)
  document.removeEventListener('visibilitychange', onVisibility)
  clearInterval(timer)
  clearTimeout(reopening)
  realtime.unbind()
})

// Fixed, uneven spread so the snow never lines up in rows.
const flakes = Array.from({ length: 40 }, (_, i) => ({
  left: `${(i * 37.3) % 100}%`,
  width: `${2 + (i * 7) % 4}px`,
  height: `${2 + (i * 7) % 4}px`,
  opacity: 0.35 + ((i * 3) % 5) / 10,
  animationDuration: `${16 + (i * 5) % 14}s`,
  animationDelay: `-${(i * 11) % 30}s`,
  '--drift': `${((i * 29) % 100) - 50}px`,
}))
</script>

<template>
  <Head title="Happy Holidays">
    <link v-if="dark" rel="stylesheet" href="https://fonts.bunny.net/css?family=young-serif:400&display=swap" />
  </Head>

  <div :class="['holiday', dark ? 'is-night' : 'is-day']">
    <template v-if="dark">
      <img class="stars" src="/images/holiday/stars-night.svg" alt="" />
      <img class="campus" src="/images/holiday/campus-night.svg" alt="" />
      <img class="parol" src="/images/holiday/parol-night.svg" alt="" />
      <div class="snow" aria-hidden="true"><i v-for="(style, i) in flakes" :key="i" :style="style" /></div>
    </template>
    <template v-else>
      <img class="garland" src="/images/holiday/garland-day.svg" alt="" />
      <img class="campus" src="/images/holiday/campus-day.svg" alt="" />
    </template>

    <header>
      <img class="logo" :src="dark ? '/images/atlas-logo-white.png' : '/images/atlas-logo-compact.png?v=2'" alt="Atlas" />
    </header>

    <main>
      <h1>Merry Christmas and Happy Holidays{{ name ? `, ${name}` : '' }}</h1>
      <p class="lead">{{ message }}</p>

      <div class="opens">
        <p>Atlas opens again on <span class="date">{{ opensOn }}</span></p>
        <div v-if="parts" class="countdown" role="timer" aria-live="off">
          <span v-for="p in parts" :key="p.label"><b>{{ p.value }}</b> {{ p.label }}</span>
        </div>
        <p v-else class="soon">Opening Atlas for you. This takes up to a minute.</p>
      </div>

      <div class="actions">
        <button v-if="canSkip" type="button" class="btn primary" :disabled="sending" @click="post('holiday.continue')">Continue to Atlas</button>
        <button type="button" class="btn" :disabled="sending" @click="signOut">Sign out</button>
      </div>
      <p class="sos">In an emergency? <button type="button" @click="sos?.openPicker()">Open SOS</button></p>
    </main>
  </div>

  <SosFloatingButton ref="sos" :trigger-route="isStudent ? 'student-portal.sos.trigger' : 'sos.trigger'" @triggered="isStudent ? null : onSosTriggered($event)" />
  <template v-if="!isStudent">
    <NoticeQueueModal ref="notices" emergency-only />
    <EmergencyBorderOverlay :active="hasActiveEmergency" />
    <SosResponderAlertModal v-if="canRespond" ref="responder" />
    <EmergencyBorderOverlay v-if="canRespond" :active="hasActiveSosAlert" />
    <SosMyStatusModal ref="myStatus" />
  </template>
</template>

<style scoped>
.holiday { position: relative; display: flex; min-height: 100vh; min-height: 100dvh; flex-direction: column; overflow: hidden; font-size: 17px; line-height: 1.6; }
.campus { position: absolute; bottom: 0; max-width: none; height: auto; }
.logo { display: block; width: auto; }
header, main { position: relative; z-index: 2; }
h1 { text-wrap: balance; overflow-wrap: anywhere; }
.lead { white-space: pre-line; overflow-wrap: anywhere; }
.opens p { font-weight: 600; }
.date { white-space: nowrap; }
.countdown { display: flex; flex-wrap: wrap; gap: 4px 22px; min-height: 40px; }
.countdown b { font-size: 24px; font-weight: 600; font-variant-numeric: tabular-nums; }
.actions { display: flex; flex-wrap: wrap; gap: 12px; }
.btn { display: inline-flex; height: 48px; align-items: center; justify-content: center; padding: 0 24px; border-radius: 10px; font-size: 16px; font-weight: 600; white-space: nowrap; }
.btn:disabled { opacity: .6; }
.btn:focus-visible, .sos button:focus-visible { outline: 3px solid #E9B949; outline-offset: 3px; }
.sos { font-size: 15px; }
.sos button { text-decoration: underline; text-underline-offset: 2px; }

/* Dark mode: Christmas Eve on campus, one lit parol, text on the left. */
.is-night { background: #0B3A2F; color: #F6EED9; }
.is-night .stars { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; object-position: top; }
.is-night .campus { left: 0; width: max(100%, 990px); }
.is-night .parol { position: absolute; top: 0; right: 9.5vw; width: min(31vw, 58vh); }
.is-night header { padding: 32px 6vw 0; }
.is-night .logo { height: 36px; }
.is-night main { box-sizing: content-box; width: 46vw; max-width: 760px; padding: clamp(28px, 7vh, 80px) 6vw 150px; }
.is-night h1 { font-family: 'Young Serif', Georgia, serif; font-size: clamp(36px, 4.3vw, 64px); font-weight: 400; line-height: 1.12; letter-spacing: -.01em; }
.is-night .lead { max-width: 34em; margin-top: 20px; color: #E3DDC6; font-size: clamp(17px, 1.4vw, 20px); }
.is-night .opens { margin: 26px 0 28px; }
.is-night .opens p { color: #F4D27A; }
.is-night .btn { border: 1.5px solid #8FB0A0; }
.is-night .btn:hover { background: #124B3D; }
.is-night .btn.primary { border-color: #F0C35A; background: #F0C35A; color: #12332A; }
.is-night .btn.primary:hover { background: #F7D27A; }
.is-night .sos { margin-top: 18px; color: #C9D6C8; }

.snow { position: absolute; inset: 0; z-index: 1; overflow: hidden; pointer-events: none; }
.snow i { position: absolute; top: -8px; border-radius: 50%; background: #FFFDF5; animation: snowfall linear infinite; }
@keyframes snowfall { to { transform: translate(var(--drift), 105vh); } }

/* Light mode: white page, a string of parols, text in the center. */
.is-day { background: #FFF; color: #33473F; text-align: center; }
.is-day .garland { position: absolute; top: 0; left: 50%; width: max(100%, 900px); max-width: none; transform: translateX(-50%); }
.is-day .campus { left: 50%; width: max(100%, 990px); transform: translateX(-50%); }
.is-day header { padding: max(110px, 9.5vw) 24px 0; }
.is-day .logo { height: 40px; margin: 0 auto; }
.is-day main { width: 100%; max-width: 840px; margin: 0 auto; padding: 26px 24px max(270px, 22vw); }
.is-day h1 { color: #123F2F; font-family: Poppins, sans-serif; font-size: clamp(32px, 3.7vw, 54px); font-weight: 600; line-height: 1.15; letter-spacing: -.025em; }
.is-day .lead { margin-top: 16px; font-size: clamp(17px, 1.35vw, 19px); }
.is-day .opens { margin: 20px 0 24px; }
.is-day .opens p { color: #B3262E; }
.is-day .countdown { justify-content: center; }
.is-day .countdown b { color: #123F2F; }
.is-day .actions { justify-content: center; }
.is-day .btn { border: 1.5px solid #B9CBC2; background: #FFF; color: #123F2F; }
.is-day .btn:hover { background: #F1F6F3; }
.is-day .btn.primary { border-color: #17694A; background: #17694A; color: #FFF; }
.is-day .btn.primary:hover { background: #12563C; }
.is-day .sos { margin-top: 16px; color: #52675E; }

/* Short laptop screens: keep the building in view without scrolling. */
@media (min-width: 761px) and (max-height: 800px) {
  .is-day .garland { top: -60px; }
  .is-day header { padding-top: 84px; }
  .is-day .logo { height: 32px; }
  .is-day main { padding: 14px 24px 210px; }
  .is-day h1 { font-size: clamp(30px, 3vw, 42px); }
  .is-day .lead { margin-top: 8px; }
  .is-day .opens { margin: 12px 0 14px; }
  .is-day .sos { margin-top: 10px; }
}
@media (max-width: 990px) { .is-night .campus { right: 0; left: auto; } }
@media (max-width: 760px) {
  .btn { flex: 1 1 auto; padding: 0 16px; }
  .opens p { font-size: 15px; }
  .is-night header { padding: 24px 24px 0; }
  .is-night main { box-sizing: border-box; width: 100%; padding: 168px 24px 196px; }
  .is-night h1 { font-size: 36px; }
  .is-night .parol { right: 14px; width: 178px; }
  .is-night .campus { right: auto; left: calc(50% - 508px); width: 760px; }
  .is-day header { padding-top: 170px; }
  .is-day .logo { height: 34px; }
  .is-day main { padding-bottom: 196px; }
  .is-day .garland { left: calc(50% + 226px); width: 860px; }
  .is-day .campus { width: 760px; }
}
@media (prefers-reduced-motion: reduce) { .snow { display: none; } }
</style>
