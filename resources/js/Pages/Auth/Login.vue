<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue'
import { Head } from '@inertiajs/vue3'
import Swal from 'sweetalert2'
import { usePage } from '@inertiajs/vue3'
import {
  DevicePhoneMobileIcon,
} from '@heroicons/vue/24/outline'

const isLoading = ref(false)

const showAlert = (options) => Swal.fire({ ...options })

const page = usePage()
const appVersion = computed(() => page.props.appVersion?.current ?? '1.0.0')
const atlasGoVersion = computed(() => page.props.atlasGoVersion ?? '1.0.0')
const showMobileAppMenu = ref(false)

// The orbiting position-marker in the brand panel is the page's one ambient
// motion; skip it for people who've asked for reduced motion.
const prefersReducedMotion = ref(false)
onMounted(() => {
  try {
    prefersReducedMotion.value = window.matchMedia('(prefers-reduced-motion: reduce)').matches
  } catch {
    prefersReducedMotion.value = false
  }
})

// Coming back from Google with the Back button restores this page as it was left, so make the button usable again.
const onPageShow = (e) => { if (e.persisted) isLoading.value = false }
onMounted(() => window.addEventListener('pageshow', onPageShow))
onBeforeUnmount(() => window.removeEventListener('pageshow', onPageShow))

// Server-side Google OAuth reports failures (wrong domain, no account, inactive…) as a flash.
watch(() => page.props.flash?.error, (msg) => {
  if (msg) showAlert({ icon: 'error', title: 'Login Failed', text: String(msg) })
}, { immediate: true })

// e.g. the idle-timeout sign-out ("You were signed out after N minutes of inactivity.").
watch(() => page.props.flash?.warning, (msg) => {
  if (msg) showAlert({ icon: 'info', title: 'Signed out', text: String(msg) })
}, { immediate: true })

watch(() => page.props.errors, (errs) => {
  if (!errs) return
  const emailErr = errs.email || (Array.isArray(errs.email) ? errs.email[0] : null)
  const msg = emailErr || (typeof errs === 'string' ? errs : null)
  if (!msg) return
  if (String(msg).includes('Unable to logged in')) {
    showAlert({ icon: 'error', title: 'Unable to log in', text: 'Contact MIS administrator.' })
  } else {
    showAlert({ icon: 'error', title: 'Login Failed', text: String(msg) })
  }
}, { immediate: true })

// Full-page redirect to Google (server-side OAuth); the callback lands on the dashboard.
const googleLogin = () => {
  if (isLoading.value) return
  isLoading.value = true
  window.location.href = '/auth/google'
}
</script>

<template>
  <Head title="Atlas — Centralized MIS" />

  <div class="site">
    <div class="school">
      <img src="/images/login/pshs-emblem.png" alt="" class="school-logo" />
      <p class="school-name">
        <span class="school-full">Philippine Science High School</span>
        <span class="school-short">PSHS-CRC</span>
        <span class="school-campus">Caraga Region Campus in Butuan City</span>
      </p>
    </div>

    <div class="app-link-wrap">
      <button type="button" class="app-link" aria-label="Get the AtlasGo mobile app" :aria-expanded="showMobileAppMenu" @click="showMobileAppMenu = !showMobileAppMenu">
        <DevicePhoneMobileIcon class="app-link-icon" />
        <span class="app-link-text">Get AtlasGo</span>
      </button>
      <div v-if="showMobileAppMenu" class="app-menu-backdrop" @click="showMobileAppMenu = false" />
      <Transition name="app-menu">
        <div v-if="showMobileAppMenu" class="app-menu">
          <p class="app-menu-title">AtlasGo mobile app</p>
          <a href="/downloads/atlasgo" class="app-menu-option">
            <span class="app-menu-option-label">Android</span>
            <span class="app-menu-option-sub">Direct download · v{{ atlasGoVersion }}</span>
          </a>
          <a href="https://apps.apple.com/app/id6789103155" target="_blank" rel="noopener noreferrer" class="app-menu-option">
            <span class="app-menu-option-label">iOS</span>
            <span class="app-menu-option-sub">App Store · Free</span>
          </a>
          <p class="app-menu-note">Not yet on Google Play — you'll see an "Unknown sources" prompt when installing on Android.</p>
        </div>
      </Transition>
    </div>

    <div class="split">
      <!-- Left: brand panel -->
      <div class="panel panel-brand">
        <div class="panel-brand-base" />
        <div class="panel-brand-glow" />
        <div class="panel-brand-dotgrid" aria-hidden="true" />
        <img src="/images/login/campus-facade.svg" alt="" class="panel-brand-campus" />

        <div class="panel-brand-inner">
          <!-- Constellation: the logo's node motif as a living network. Five core
               nodes (the "a" mark's arrangement), satellite nodes, and one
               position-marker orbiting — the panel's single ambient motion. -->
          <svg class="system-illustration" viewBox="0 0 400 260" aria-hidden="true">
            <defs>
              <radialGradient id="nodeFill" cx="38%" cy="32%" r="75%">
                <stop offset="0%" stop-color="#ffffff" />
                <stop offset="100%" stop-color="#BFE0FD" />
              </radialGradient>
              <radialGradient id="coreGlow" cx="50%" cy="50%" r="50%">
                <stop offset="0%" stop-color="#0088F0" stop-opacity=".55" />
                <stop offset="100%" stop-color="#0088F0" stop-opacity="0" />
              </radialGradient>
              <linearGradient id="linkGrad" x1="0" y1="0" x2="1" y2="0">
                <stop offset="0%" stop-color="#6FD0FF" stop-opacity=".15" />
                <stop offset="50%" stop-color="#9BDCFF" stop-opacity=".85" />
                <stop offset="100%" stop-color="#6FD0FF" stop-opacity=".15" />
              </linearGradient>
            </defs>

            <!-- Atmosphere + orbit rings -->
            <circle cx="200" cy="130" r="120" fill="url(#coreGlow)" opacity=".5" />
            <circle class="illustration-ring" cx="200" cy="130" r="118" />
            <circle class="illustration-ring illustration-ring-inner" cx="200" cy="130" r="78" />
            <path id="orbitPath" class="illustration-orbit-path" d="M 200 130 m -118 0 a 118 118 0 1 0 236 0 a 118 118 0 1 0 -236 0" />
            <circle r="3.5" class="illustration-orbit-dot" v-if="!prefersReducedMotion">
              <animateMotion dur="26s" repeatCount="indefinite">
                <mpath href="#orbitPath" />
              </animateMotion>
            </circle>

            <!-- Satellite links -->
            <line class="illustration-link-thin" x1="88" y1="118" x2="118" y2="124" />
            <line class="illustration-link-thin" x1="216" y1="90" x2="236" y2="62" />
            <line class="illustration-link-thin" x1="216" y1="90" x2="262" y2="110" />
            <line class="illustration-link-thin" x1="168" y1="196" x2="206" y2="174" />
            <line class="illustration-link-thin" x1="304" y1="150" x2="332" y2="176" />

            <!-- Core links -->
            <path class="illustration-link" d="M112 158 C130 158 142 132 176 118" />
            <path class="illustration-link" d="M176 118 C204 128 214 150 236 158" />
            <path class="illustration-link" d="M236 158 C262 150 274 132 296 118" />

            <!-- Node halos -->
            <g class="illustration-halo">
              <circle cx="112" cy="158" r="26" />
              <circle cx="176" cy="118" r="26" />
              <circle cx="236" cy="158" r="26" />
              <circle cx="296" cy="118" r="26" />
            </g>

            <!-- Satellites -->
            <circle class="illustration-sat" cx="88" cy="118" r="4" />
            <circle class="illustration-sat" cx="216" cy="90" r="6.5" />
            <circle class="illustration-sat" cx="236" cy="62" r="9" />
            <circle class="illustration-sat" cx="168" cy="196" r="3.5" />
            <circle class="illustration-sat" cx="332" cy="176" r="5" />
            <circle class="illustration-sat illustration-sat-dim" cx="52" cy="190" r="3" />
            <circle class="illustration-sat illustration-sat-dim" cx="352" cy="82" r="3" />

            <!-- Core nodes -->
            <circle class="illustration-node" cx="112" cy="158" r="17" />
            <circle class="illustration-node" cx="176" cy="118" r="17" />
            <circle class="illustration-node" cx="236" cy="158" r="17" />
            <circle class="illustration-node" cx="296" cy="118" r="17" />

            <!-- Live pulse on the lead node -->
            <circle class="illustration-pulse" cx="296" cy="118" r="17" v-if="!prefersReducedMotion">
              <animate attributeName="r" values="17;34" dur="3.2s" repeatCount="indefinite" />
              <animate attributeName="opacity" values=".55;0" dur="3.2s" repeatCount="indefinite" />
            </circle>
          </svg>

          <img src="/images/atlas-logo-white.png?v=2" alt="Atlas" class="atlas-logo" />

          <h1 class="tagline font-brand">Charting the way forward to digital transformation.</h1>

          <p class="lede">
            The centralized campus management system for HR, faculty loading, student services and operations.
          </p>
        </div>
      </div>

      <!-- Right: sign-in panel -->
      <div class="panel panel-form">
        <div class="panel-form-glow" aria-hidden="true" />
        <div class="form-inner">
          <div class="lc-icon-wrap">
            <img src="/images/atlas-mark.png?v=2" alt="" class="lc-icon" />
          </div>

          <h2 class="form-title">Sign in to Atlas</h2>

          <button @click="googleLogin" :disabled="isLoading" class="gbtn">
            <svg class="g-icon" viewBox="0 0 24 24" aria-hidden="true">
              <path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/>
              <path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/>
              <path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l3.66-2.84z"/>
              <path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"/>
            </svg>
            <span>{{ isLoading ? 'Signing in…' : 'Continue with Google' }}</span>
            <svg v-if="isLoading" class="g-spin" fill="none" viewBox="0 0 24 24">
              <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
              <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4l3-3-3-3v4a8 8 0 00-8 8h4z"/>
            </svg>
          </button>

          <div class="form-foot">
            <span>© {{ new Date().getFullYear() }} PSHS-CRC</span>
            <span class="form-foot-sep" />
            <span>v{{ appVersion }}</span>
            <span class="form-foot-sep" />
            <a href="/developer" class="dev-link">Developers' Information</a>
            <template v-if="page.props.statusPageUrl">
              <span class="form-foot-sep" />
              <a :href="page.props.statusPageUrl" class="dev-link" target="_blank" rel="noopener">System status</a>
            </template>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }

.site {
  --navy:      #0A2A5E;
  --navy-2:    #073E85;
  --navy-dark: #061A3D;
  --blue:      #0068D6;
  --cyan:      #0088F0;
  --cyan-lt:   #92CBFC;
  --cyan-pale: #BFE0FD;
  --orange:    #6FD0FF;
  
  --bg:        #ffffff;
  --bg-tint:   #F5F9FF;
  --border:    #e6edf5;
  --ink:       #0A2A5E;
  --body:      #3a4a63;
  --muted:     #64748b;

  min-height: 100vh;
  min-height: 100dvh;
  position: relative;
  background: var(--bg);
  font-family: 'Inter', system-ui, Arial, sans-serif;
  color: var(--body);
}

/* ── Corner chrome ─────────── */
.school { position: absolute; top: 40px; left: 64px; z-index: 5; display: flex; align-items: center; gap: 14px; color: #fff; }
.school-logo { width: 48px; height: 48px; flex-shrink: 0; }
.school-name { display: flex; flex-direction: column; gap: 2px; line-height: 1.3; }
.school-full, .school-short { font-size: 1rem; font-weight: 600; letter-spacing: -.01em; }
.school-short { display: none; }
.school-campus { font-size: .84rem; color: #DCEDFE; }

.app-link-wrap { position: absolute; top: 47px; right: 64px; z-index: 5; }
.app-link {
  display: flex; align-items: center; gap: 7px;
  padding: 8px 15px; background: #fff; border: 1px solid var(--border);
  border-radius: 10px; font-size: .78rem; font-weight: 600; color: var(--ink);
  cursor: pointer; box-shadow: 0 2px 10px rgba(10,42,94,.06);
  transition: border-color .15s, color .15s, box-shadow .15s;
}
.app-link:hover { border-color: var(--cyan-lt); color: var(--blue); box-shadow: 0 6px 18px rgba(0,104,214,.14); }
.app-link:focus-visible { outline: 2px solid var(--cyan); outline-offset: 2px; }
.app-link-icon { width: 14px; height: 14px; }

.app-menu {
  position: absolute; top: calc(100% + 10px); right: 0;
  width: 240px; text-align: left;
  background: #fff; border: 1px solid var(--border); border-radius: 14px;
  padding: 10px; box-shadow: 0 14px 36px rgba(10,42,94,.16);
}
.app-menu-title { font-size: .7rem; font-weight: 600; color: var(--muted); padding: 4px 10px 6px; }
.app-menu-option {
  display: flex; flex-direction: column; gap: 1px;
  padding: 9px 10px; border-radius: 9px;
  text-decoration: none; transition: background .15s;
}
a.app-menu-option:hover { background: var(--bg-tint); }
.app-menu-option-label { font-size: .78rem; font-weight: 700; color: var(--ink); }
.app-menu-option-sub { font-size: .68rem; color: var(--muted); }
.app-menu-note {
  font-size: .62rem; color: #94a3b8; line-height: 1.5;
  padding: 8px 10px 2px; border-top: 1px solid var(--border); margin-top: 6px;
}
.app-menu-backdrop { position: fixed; inset: 0; z-index: -1; }
.app-menu-enter-active { transition: opacity .15s ease, transform .15s ease; }
.app-menu-leave-active { transition: opacity .12s ease, transform .12s ease; }
.app-menu-enter-from,
.app-menu-leave-to { opacity: 0; transform: translateY(-4px) scale(.98); }

/* ── Split layout ─────────── */
.split { display: flex; min-height: 100vh; min-height: 100dvh; }
.panel { display: flex; align-items: center; position: relative; }

/* ── Brand panel — the bold move: a real Atlas-blue panel, not a tint ── */
.panel-brand {
  flex: 0 0 56%;
  padding: 64px;
  overflow: hidden;
  isolation: isolate;
}
.panel-brand-base {
  position: absolute; inset: 0; z-index: -3;
  background:
    radial-gradient(ellipse 70% 55% at 100% 100%, rgba(111,208,255,.40) 0%, transparent 70%),
    linear-gradient(160deg, #0058C4 0%, var(--blue) 50%, #0079E6 100%);
}
.panel-brand-glow {
  position: absolute; z-index: -2; pointer-events: none;
  width: 760px; height: 760px; left: -260px; top: -300px; border-radius: 50%;
  background: radial-gradient(circle, rgba(146,203,252,.22) 0%, transparent 62%);
}
.panel-brand-dotgrid {
  position: absolute; inset: 0; z-index: -1; pointer-events: none;
  background-image: radial-gradient(circle, rgba(255,255,255,.10) 1.4px, transparent 1.4px);
  background-size: 26px 26px;
  -webkit-mask-image: radial-gradient(ellipse 70% 60% at 30% 20%, #000 30%, transparent 80%);
  mask-image: radial-gradient(ellipse 70% 60% at 30% 20%, #000 30%, transparent 80%);
}
/* The academic building, drawn faint in the file itself so the panel still reads as Atlas blue. */
.panel-brand-campus {
  position: absolute; z-index: -1; left: 0; bottom: 0; width: 100%; height: auto;
  pointer-events: none;
}
.panel-brand-inner {
  position: relative; z-index: 1;
  max-width: 620px; width: 100%;
  animation: fade-rise .5s ease-out both;
}

.panel-form {
  flex: 0 0 44%;
  justify-content: center;
  background: var(--bg);
}
.panel-form-glow {
  position: absolute; inset: 0; z-index: 0; pointer-events: none;
  background: radial-gradient(ellipse 60% 46% at 50% 32%, rgba(0,136,240,.06), transparent 70%);
}
.form-inner {
  position: relative; z-index: 1;
  max-width: 420px; margin: 0 auto; width: 100%;
  animation: fade-rise .55s ease-out .12s both;
}

@keyframes fade-rise {
  from { opacity: 0; transform: translateY(12px); }
  to   { opacity: 1; transform: translateY(0); }
}

/* ── Brand panel content ─────────── */
/* ── System illustration ─────────── */
.system-illustration { display: block; width: 400px; max-width: 100%; height: auto; margin: 0 0 30px -40px; overflow: visible; }
.illustration-ring { fill: none; stroke: rgba(146,203,252,.16); stroke-width: 1; }
.illustration-ring-inner { stroke-dasharray: 2 6; stroke: rgba(146,203,252,.22); }
.illustration-orbit-path { fill: none; stroke: none; }
.illustration-orbit-dot { fill: #fff; filter: drop-shadow(0 0 6px rgba(111,208,255,1)); }
.illustration-link { fill: none; stroke: url(#linkGrad); stroke-width: 3; stroke-linecap: round; }
.illustration-link-thin { stroke: rgba(146,203,252,.4); stroke-width: 1; stroke-linecap: round; }
.illustration-halo circle { fill: rgba(0,136,240,.28); filter: blur(9px); }
.illustration-node { fill: url(#nodeFill); filter: drop-shadow(0 4px 10px rgba(0,60,140,.45)); }
.illustration-sat { fill: #8FD3FF; filter: drop-shadow(0 0 4px rgba(111,208,255,.7)); }
.illustration-sat-dim { fill: rgba(146,203,252,.45); filter: none; }
.illustration-pulse { fill: none; stroke: #8FD3FF; stroke-width: 1.5; }

.tagline {
  font-size: clamp(2rem, 3vw, 3.1rem); font-weight: 600; color: #fff;
  line-height: 1.16; letter-spacing: -.028em; text-wrap: balance; margin-bottom: 18px;
}
.lede { font-size: 1.05rem; line-height: 1.6; color: #DCEDFE; max-width: 29em; text-wrap: pretty; }

/* ── Sign-in content ─────────── */
.lc-icon-wrap {
  width: 56px; height: 56px; border-radius: 16px;
  background: #fff; border: 1px solid var(--border);
  display: flex; align-items: center; justify-content: center;
  box-shadow: 0 8px 22px rgba(0,104,214,.16);
  margin-bottom: 24px;
}
.lc-icon { width: 34px; height: 34px; object-fit: contain; }

.form-title { font-size: 1.6rem; font-weight: 700; color: var(--ink); letter-spacing: -.02em; margin-bottom: 24px; }
.form-sub   { font-size: .85rem; color: var(--muted); margin-bottom: 30px; }

.gbtn {
  display: flex; align-items: center; justify-content: center; gap: 12px; width: 100%;
  min-height: 58px; padding: 0 20px; background: #fff; border: 1px solid #D3E0F0; border-radius: 29px;
  font-size: 1.05rem; font-weight: 600; color: var(--ink); cursor: pointer;
  box-shadow: 0 10px 26px rgba(10,42,94,.12);
  transition: background-color .15s, border-color .15s, box-shadow .15s;
}
.gbtn:hover:not(:disabled) { border-color: var(--cyan-lt); box-shadow: 0 12px 30px rgba(0,104,214,.2); }
.gbtn:active:not(:disabled) { background: #EAF3FE; }
.gbtn:focus-visible { outline: 2px solid var(--cyan); outline-offset: 3px; }
.gbtn:disabled { cursor: progress; }
.g-icon { width: 22px; height: 22px; flex-shrink: 0; }
.atlas-logo { display: none; }
.g-spin  { width: 16px; height: 16px; animation: spin .75s linear infinite; color: var(--blue); flex-shrink: 0; }
@keyframes spin { to { transform: rotate(360deg); } }

.form-foot {
  display: flex; align-items: center; flex-wrap: wrap; row-gap: 8px;
  margin-top: 28px; font-size: .68rem; color: var(--muted);
}
.form-foot-sep {
  width: 1px; height: 10px; flex-shrink: 0;
  background: var(--border); margin: 0 10px;
}
.dev-link { color: var(--muted); text-decoration: none; transition: color .2s; width: fit-content; }
.dev-link:hover { color: var(--blue); }

@media (prefers-reduced-motion: reduce) {
  .panel-brand-inner, .form-inner { animation: none; }
}

/* ── Responsive ─────────── */
/* Side by side: lift the text so it ends above the roof; laptops get a slightly smaller graphic. */
@media (min-width: 861px) {
  .panel-brand { padding-top: 104px; padding-bottom: 206px; }
}
@media (min-width: 861px) and (max-height: 860px) {
  .system-illustration { width: 300px; margin: 0 0 18px -30px; }
}

@media (max-width: 1000px) {
  .school { left: 40px; }
  .app-link-wrap { right: 40px; }
  .lede { font-size: .95rem; }
  .form-inner { padding: 0; }
  .panel-form { padding: 56px 40px; }
}

/* ── Phones and small tablets: one full blue screen. School on top, Atlas and the button in the
      middle, campus and links at the bottom. The two panels become plain halves of that screen. ── */
@media (max-width: 860px) {
  .split { flex-direction: column; position: relative; isolation: isolate; overflow: hidden; }
  .panel { position: static; justify-content: center; background: none; padding: 0 28px; }
  .panel-brand { flex: 1 0 0; align-items: flex-end; overflow: visible; isolation: auto; padding-top: calc(92px + env(safe-area-inset-top)); }
  .panel-form { flex: 1 0 0; align-items: stretch; }
  .panel-brand-base { background: linear-gradient(180deg, #0055BD 0%, #0068D6 58%, #0064CE 100%); }
  .panel-brand-glow, .panel-brand-dotgrid, .panel-form-glow, .system-illustration, .lede, .lc-icon-wrap, .form-foot-sep { display: none; }

  /* The shadow carries the lawn down behind the links. */
  .panel-brand-campus {
    --w: max(100vw, 600px);
    left: clamp(calc(100vw - var(--w)), calc(50vw - var(--w) * .4), 0px); /* flagpole in the middle, never a gap at the sides */
    bottom: calc(92px + env(safe-area-inset-bottom)); width: var(--w); max-width: none; box-shadow: 0 126px 0 rgba(91,166,242,.16);
  }

  .school { top: calc(20px + env(safe-area-inset-top)); left: 24px; gap: 10px; }
  .school-logo { width: 40px; height: 40px; }
  .school-full, .school-campus { display: none; }
  .school-short { display: block; font-size: 1.05rem; }
  .app-link-wrap { top: calc(18px + env(safe-area-inset-top)); right: 24px; }
  .app-link { height: 44px; padding: 0 14px; gap: 7px; font-size: .85rem; border-radius: 22px; background: rgba(255,255,255,.12); border-color: transparent; color: #fff; box-shadow: none; }
  .app-link:hover { background: rgba(255,255,255,.2); border-color: transparent; color: #fff; box-shadow: none; }
  .app-link:focus-visible, .gbtn:focus-visible { outline-color: #fff; }
  .app-link-icon { width: 18px; height: 18px; }
  .app-menu { position: fixed; top: calc(72px + env(safe-area-inset-top)); left: 16px; right: 16px; width: auto; }
  .app-menu-option { padding: 13px 12px; }
  .app-menu-option-label { font-size: .9rem; }
  .app-menu-option-sub { font-size: .75rem; }
  .app-menu-note { font-size: .7rem; }

  .panel-brand-inner { max-width: 460px; text-align: center; }
  .atlas-logo { display: block; height: 64px; width: auto; margin: 0 auto 22px; }
  .tagline { font-size: 1.5rem; font-weight: 500; line-height: 1.3; letter-spacing: -.015em; margin: 0 0 32px; }

  .form-inner { display: flex; flex-direction: column; max-width: 380px; margin: 0 auto; }
  /* Still read out by screen readers; the logo above says it visually. */
  .form-title { position: absolute; width: 1px; height: 1px; overflow: hidden; clip-path: inset(50%); white-space: nowrap; }
  .gbtn, .gbtn:hover:not(:disabled) { border-color: transparent; box-shadow: 0 12px 28px rgba(4,30,78,.28); }

  .form-foot { justify-content: center; gap: 8px 18px; width: 100%; max-width: 300px; margin: auto auto 0; padding: 32px 0 calc(22px + env(safe-area-inset-bottom)); font-size: .75rem; color: #fff; }
  .dev-link, .dev-link:hover { color: #fff; }
}

/* A phone held sideways: tighter, so everything stays on one screen. */
@media (max-width: 860px) and (max-height: 480px) {
  .panel-brand { padding-top: 76px; }
  .atlas-logo { display: none; }
  .tagline { margin-bottom: 20px; }
  .panel-brand-campus { bottom: -86px; }
  .form-foot { max-width: none; width: max-content; margin: auto 0 0; align-self: center; }
}

/* Short phones: a smaller campus, so the flag stays clear of the button. */
@media (max-width: 860px) and (max-height: 700px) and (min-height: 481px) {
  .panel-brand-campus { --w: max(100vw, 460px); }
}

@media (max-width: 380px) {
  .school { left: 20px; gap: 8px; }
  .app-link { padding: 0 11px; gap: 6px; }
  .app-link-wrap { right: 20px; }
  .panel { padding: 0 20px; }
  .tagline { font-size: 1.35rem; }
}
</style>
