<script setup>
import { ref, computed, watch, onMounted } from 'vue'
import { Head } from '@inertiajs/vue3'
import Swal from 'sweetalert2'
import { usePage } from '@inertiajs/vue3'
import {
  LockClosedIcon,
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

// Server-side Google OAuth reports failures (wrong domain, no account, inactive…) as a flash.
watch(() => page.props.flash?.error, (msg) => {
  if (msg) showAlert({ icon: 'error', title: 'Login Failed', text: String(msg) })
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
    <a href="/" class="brand-mark" aria-label="Atlas home">
      <img src="/images/atlas-logo-white.png" alt="Atlas" class="brand-logo" />
    </a>

    <div class="app-link-wrap">
      <button type="button" class="app-link" @click="showMobileAppMenu = !showMobileAppMenu">
        <DevicePhoneMobileIcon class="app-link-icon" />
        Get the App
      </button>
      <Transition name="app-menu">
        <div v-if="showMobileAppMenu" class="app-menu">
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

        <div class="panel-brand-inner">
          <p class="kicker"><span class="kicker-dot" />PSHS-CRC in Butuan City</p>

          <!-- System illustration: a line-art workstation + server, with a
               single position-marker orbiting behind it — the panel's one
               deliberate motion, standing in for "the system, in motion." -->
          <svg class="system-illustration" viewBox="0 0 360 220" aria-hidden="true">
            <path id="orbitPath" class="illustration-orbit-path" d="M 170 110 m -95 0 a 95 95 0 1 0 190 0 a 95 95 0 1 0 -190 0" />
            <circle r="3" class="illustration-orbit-dot" v-if="!prefersReducedMotion">
              <animateMotion dur="24s" repeatCount="indefinite">
                <mpath href="#orbitPath" />
              </animateMotion>
            </circle>

            <!-- Monitor -->
            <rect class="illustration-line" x="24" y="24" width="168" height="112" rx="10" />
            <rect class="illustration-line" x="96" y="136" width="24" height="14" />
            <rect class="illustration-line" x="76" y="150" width="64" height="6" rx="3" />
            <circle class="illustration-dim" cx="36" cy="36" r="2" />
            <circle class="illustration-dim" cx="46" cy="36" r="2" />
            <rect class="illustration-accent-fill" x="44" y="96" width="14" height="24" />
            <rect class="illustration-accent-fill" x="64" y="80" width="14" height="40" />
            <rect class="illustration-accent-fill" x="84" y="64" width="14" height="56" />
            <polyline class="illustration-accent" points="146,52 158,42 168,56 180,38" />

            <!-- Cable -->
            <path class="illustration-cable" d="M192,86 C204,86 204,100 210,100" />

            <!-- Server -->
            <rect class="illustration-line" x="210" y="10" width="80" height="190" rx="8" />
            <line class="illustration-line" x1="210" y1="58" x2="290" y2="58" />
            <line class="illustration-line" x1="210" y1="106" x2="290" y2="106" />
            <line class="illustration-line" x1="210" y1="154" x2="290" y2="154" />
            <circle class="illustration-status-a" cx="228" cy="34" r="3" />
            <circle class="illustration-status-b" cx="240" cy="34" r="3" />
          </svg>

          <h1 class="tagline font-heading">Charting the way forward to digital transformation.</h1>

          <p class="lede">
            Atlas is the centralized, cloud-native campus management system of PSHS-CRC —
            HR, faculty loading, student services, and operations, unified in one platform.
          </p>
        </div>
      </div>

      <!-- Right: sign-in panel -->
      <div class="panel panel-form">
        <div class="panel-form-glow" aria-hidden="true" />
        <div class="form-inner">
          <div class="lc-icon-wrap">
            <img src="/images/atlas-mark.png" alt="" class="lc-icon" />
          </div>

          <h2 class="form-title">Sign in to Atlas</h2>
          <p class="form-sub">One login. Every tool you need today.</p>

          <button @click="googleLogin" :disabled="isLoading" class="gbtn">
            <span class="g-icon-wrap">
              <svg class="g-icon" viewBox="0 0 24 24" aria-hidden="true">
                <path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/>
                <path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/>
                <path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l3.66-2.84z"/>
                <path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"/>
              </svg>
            </span>
            <span class="g-label">{{ isLoading ? 'Signing in…' : 'Continue with your PSHS-CRC Google Account' }}</span>
            <svg v-if="isLoading" class="g-spin" fill="none" viewBox="0 0 24 24">
              <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"/>
              <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v4l3-3-3-3v4a8 8 0 00-8 8h4z"/>
            </svg>
          </button>

          <div class="lc-notice">
            <LockClosedIcon class="notice-icon" />
            <span>Only <strong>@crc.pshs.edu.ph</strong> accounts are authorized to sign in.</span>
          </div>

          <div class="form-foot">
            <span>© 2026 PSHS-CRC</span>
            <span class="form-foot-sep" />
            <span>v{{ appVersion }}</span>
            <span class="form-foot-sep" />
            <a href="/developer" class="dev-link">Developers' Information</a>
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
  --gold:      #6FD0FF;

  --bg:        #ffffff;
  --bg-tint:   #F5F9FF;
  --border:    #e6edf5;
  --ink:       #0a1040;
  --body:      #3a4a63;
  --muted:     #64748b;

  min-height: 100vh;
  min-height: 100dvh;
  position: relative;
  background: var(--bg);
  font-family: 'Inter', 'Figtree', system-ui, Arial, sans-serif;
  color: var(--body);
}

/* ── Corner chrome ─────────── */
.brand-mark { position: absolute; top: 32px; left: 40px; z-index: 5; line-height: 0; }
.brand-logo { height: 46px; width: auto; }

.app-link-wrap { position: absolute; top: 26px; right: 40px; z-index: 5; }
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
.app-menu-enter-active { transition: opacity .15s ease, transform .15s ease; }
.app-menu-leave-active { transition: opacity .12s ease, transform .12s ease; }
.app-menu-enter-from,
.app-menu-leave-to { opacity: 0; transform: translateY(-4px) scale(.98); }

/* ── Split layout ─────────── */
.split { display: flex; min-height: 100vh; min-height: 100dvh; }
.panel { display: flex; align-items: center; position: relative; }

/* ── Brand panel — the bold move: a real navy panel, not a tint ── */
.panel-brand {
  flex: 0 0 56%;
  padding: 64px;
  overflow: hidden;
  isolation: isolate;
}
.panel-brand-base {
  position: absolute; inset: 0; z-index: -3;
  background: linear-gradient(155deg, var(--navy-dark) 0%, var(--navy) 45%, var(--navy-2) 78%, var(--blue) 130%);
}
.panel-brand-glow {
  position: absolute; z-index: -2; pointer-events: none;
  width: 620px; height: 620px; right: -220px; top: -180px; border-radius: 50%;
  background: radial-gradient(circle, rgba(0,136,240,.22) 0%, transparent 65%);
}
.panel-brand-dotgrid {
  position: absolute; inset: 0; z-index: -1; pointer-events: none;
  background-image: radial-gradient(circle, rgba(255,255,255,.10) 1.4px, transparent 1.4px);
  background-size: 26px 26px;
  -webkit-mask-image: radial-gradient(ellipse 70% 60% at 30% 20%, #000 30%, transparent 80%);
  mask-image: radial-gradient(ellipse 70% 60% at 30% 20%, #000 30%, transparent 80%);
}
.panel-brand-inner {
  position: relative; z-index: 1;
  max-width: 480px; margin: 0 auto; width: 100%;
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
.kicker {
  display: inline-flex; align-items: center; gap: 8px;
  font-size: .8rem; font-weight: 600; color: var(--cyan-lt);
  margin-bottom: 20px;
}
.kicker-dot { width: 6px; height: 6px; border-radius: 50%; background: var(--gold); flex-shrink: 0; }

/* ── System illustration ─────────── */
.system-illustration { display: block; width: 340px; height: auto; margin-bottom: 30px; }
.illustration-line {
  fill: none; stroke: rgba(255,255,255,.5); stroke-width: 1.4;
  stroke-linecap: round; stroke-linejoin: round;
}
.illustration-dim { fill: rgba(255,255,255,.32); }
.illustration-accent {
  fill: none; stroke: var(--cyan-lt); stroke-width: 1.4;
  stroke-linecap: round; stroke-linejoin: round;
}
.illustration-accent-fill { fill: rgba(146,203,252,.14); stroke: var(--cyan-lt); stroke-width: 1.2; }
.illustration-cable { fill: none; stroke: rgba(255,255,255,.32); stroke-width: 1.2; stroke-dasharray: 3 4; }
.illustration-status-a { fill: var(--cyan-lt); }
.illustration-status-b { fill: var(--gold); }
.illustration-orbit-path {
  fill: none; stroke: var(--cyan-lt); stroke-width: 1;
  opacity: .3; stroke-dasharray: 130 600;
}
.illustration-orbit-dot { fill: var(--cyan-lt); filter: drop-shadow(0 0 4px rgba(146,203,252,.9)); }

.tagline {
  font-size: 2.05rem; font-weight: 800; color: #ffffff;
  line-height: 1.25; letter-spacing: -.02em; margin-bottom: 16px;
}

.lede { font-size: .89rem; color: var(--cyan-pale); line-height: 1.75; max-width: 420px; }

/* ── Sign-in content ─────────── */
.lc-icon-wrap {
  width: 56px; height: 56px; border-radius: 16px;
  background: #fff; border: 1px solid var(--border);
  display: flex; align-items: center; justify-content: center;
  box-shadow: 0 8px 22px rgba(0,104,214,.16);
  margin-bottom: 24px;
}
.lc-icon { width: 34px; height: 34px; object-fit: contain; }

.form-title { font-size: 1.45rem; font-weight: 800; color: var(--ink); letter-spacing: -.01em; margin-bottom: 6px; }
.form-sub   { font-size: .85rem; color: var(--muted); margin-bottom: 30px; }

.gbtn {
  display: flex; align-items: center; gap: 12px; width: 100%;
  padding: 14px 18px; background: #fff; border: 1px solid var(--border);
  border-radius: 14px; font-size: .875rem; font-weight: 600;
  color: var(--ink); cursor: pointer;
  box-shadow: 0 2px 10px rgba(10,42,94,.06);
  transition: transform .2s, box-shadow .2s, border-color .2s;
}
.gbtn:hover:not(:disabled) {
  transform: translateY(-2px);
  border-color: var(--cyan-lt);
  box-shadow: 0 10px 30px rgba(0,104,214,.18);
}
.gbtn:active:not(:disabled) { transform: translateY(0); }
.gbtn:focus-visible { outline: 2px solid var(--cyan); outline-offset: 3px; }
.gbtn:disabled { opacity: .6; cursor: not-allowed; }
.g-icon-wrap {
  width: 36px; height: 36px; background: var(--bg-tint);
  border: 1px solid var(--border); border-radius: 10px;
  display: flex; align-items: center; justify-content: center; flex-shrink: 0;
}
.g-icon  { width: 20px; height: 20px; }
.g-label { flex: 1; text-align: left; }
.g-spin  { width: 16px; height: 16px; animation: spin .75s linear infinite; color: var(--blue); flex-shrink: 0; }
@keyframes spin { to { transform: rotate(360deg); } }

.lc-notice {
  display: flex; align-items: flex-start; gap: 8px;
  background: var(--bg-tint); border: 1px solid var(--border);
  border-radius: 12px; padding: 11px 13px;
  font-size: .74rem; color: var(--blue); margin-top: 20px; line-height: 1.5;
}
.lc-notice strong { white-space: nowrap; }
.notice-icon { width: 13px; height: 13px; flex-shrink: 0; color: var(--blue); }

.form-foot {
  display: flex; align-items: center; flex-wrap: wrap; row-gap: 8px;
  margin-top: 28px; font-size: .68rem; color: #94a3b8;
}
.form-foot-sep {
  width: 1px; height: 10px; flex-shrink: 0;
  background: var(--border); margin: 0 10px;
}
.dev-link { color: #94a3b8; text-decoration: none; transition: color .2s; width: fit-content; }
.dev-link:hover { color: var(--blue); }

@media (prefers-reduced-motion: reduce) {
  .panel-brand-inner, .form-inner { animation: none; }
}

/* ── Responsive ─────────── */
@media (max-width: 1000px) {
  .tagline { font-size: 1.85rem; }
  .panel-brand { padding: 56px 40px; }
  .form-inner { padding: 0; }
  .panel-form { padding: 56px 40px; }
}

@media (max-width: 860px) {
  .split { flex-direction: column; min-height: auto; }
  .panel-brand, .panel-form { flex: none; }
  .panel-brand { padding: 96px 32px 56px; }
  .panel-form  { padding: 48px 32px 64px; }
  .system-illustration { width: 300px; }
}

@media (max-width: 480px) {
  .brand-mark { top: 22px; left: 24px; }
  .app-link-wrap { top: 18px; right: 24px; }
  .app-link span:not(.app-link-icon) { display: none; }
  .app-link { padding: 9px; }
  .panel-brand { padding: 88px 20px 44px; }
  .panel-form  { padding: 40px 20px 48px; }
  .system-illustration { width: 230px; margin-bottom: 20px; }
  .tagline { font-size: 1.55rem; }
  .lede { font-size: .87rem; }
  .form-foot { flex-direction: column; align-items: flex-start; gap: 6px; }
  .form-foot-sep { display: none; }
}
</style>
