<script setup>
import { computed, ref, onMounted } from 'vue'
import { Head, usePage } from '@inertiajs/vue3'
import { EnvelopeIcon, PhoneIcon, ArrowTopRightOnSquareIcon } from '@heroicons/vue/24/outline'

const page = usePage()
const appVersion = computed(() => page.props.appVersion?.current ?? '1.0.0')

// Same rule as the sign-in page: the orbiting marker is the one ambient motion.
const prefersReducedMotion = ref(false)
onMounted(() => {
  try {
    prefersReducedMotion.value = window.matchMedia('(prefers-reduced-motion: reduce)').matches
  } catch {
    prefersReducedMotion.value = false
  }
})

const team = [
  {
    initials: 'JT',
    name: 'Junlou Tordos',
    role: 'Lead Developer and System Architect',
    bio: 'Designed and built Atlas end to end: the data model, the application, the AWS infrastructure and the deployment pipeline. Builds role-based management systems for Philippine government institutions.',
    contacts: [
      { icon: EnvelopeIcon, label: 'jtordos@crc.pshs.edu.ph', href: 'mailto:jtordos@crc.pshs.edu.ph' },
      { icon: PhoneIcon, label: '+63 955 559 8885', href: 'tel:+639555598885' },
      { icon: ArrowTopRightOnSquareIcon, label: 'LinkedIn', href: 'https://www.linkedin.com/in/junlou-tordos-9538a9307', external: true },
    ],
  },
  {
    initials: 'MF',
    name: 'Michael Francisco',
    role: 'Support Developer and System Analyst',
    bio: 'Handles system analysis, requirements gathering, quality assurance and end-user support. Works with campus offices so that Atlas follows how PSHS-CRC actually operates.',
    contacts: [
      { icon: EnvelopeIcon, label: 'mafrancisco@crc.pshs.edu.ph', href: 'mailto:mafrancisco@crc.pshs.edu.ph' },
    ],
  },
]

const facts = [
  { k: 'Client', v: 'Philippine Science High School – Caraga Region Campus, Butuan City' },
  { k: 'Scope', v: 'HR and payroll, faculty loading, class records, student services, procurement, document tracking, and campus requests' },
  { k: 'Status', v: 'In production at PSHS-CRC' },
  { k: 'Mobile', v: 'AtlasGo for Android and iOS' },
]

</script>

<template>
  <Head title="Development Team — Atlas" />

  <div class="site">
    <div class="split">
      <!-- Left: brand panel (same system as the sign-in page) -->
      <aside class="panel-brand">
        <div class="panel-brand-base" />
        <div class="panel-brand-glow" />
        <div class="panel-brand-dotgrid" aria-hidden="true" />

        <div class="panel-brand-inner">
          <a href="/" class="brand-mark" aria-label="Atlas home">
            <img src="/images/atlas-logo-white.png?v=2" alt="Atlas" class="brand-logo" />
          </a>

          <div class="brand-body">
            <svg class="system-illustration" viewBox="0 0 360 220" aria-hidden="true">
              <path id="orbitPath" class="illustration-orbit-path" d="M 170 110 m -95 0 a 95 95 0 1 0 190 0 a 95 95 0 1 0 -190 0" />
              <circle r="3" class="illustration-orbit-dot" v-if="!prefersReducedMotion">
                <animateMotion dur="24s" repeatCount="indefinite">
                  <mpath href="#orbitPath" />
                </animateMotion>
              </circle>
              <rect class="illustration-line" x="24" y="24" width="168" height="112" rx="10" />
              <rect class="illustration-line" x="96" y="136" width="24" height="14" />
              <rect class="illustration-line" x="76" y="150" width="64" height="6" rx="3" />
              <circle class="illustration-dim" cx="36" cy="36" r="2" />
              <circle class="illustration-dim" cx="46" cy="36" r="2" />
              <rect class="illustration-accent-fill" x="44" y="96" width="14" height="24" />
              <rect class="illustration-accent-fill" x="64" y="80" width="14" height="40" />
              <rect class="illustration-accent-fill" x="84" y="64" width="14" height="56" />
              <polyline class="illustration-accent" points="146,52 158,42 168,56 180,38" />
              <path class="illustration-cable" d="M192,86 C204,86 204,100 210,100" />
              <rect class="illustration-line" x="210" y="10" width="80" height="190" rx="8" />
              <line class="illustration-line" x1="210" y1="58" x2="290" y2="58" />
              <line class="illustration-line" x1="210" y1="106" x2="290" y2="106" />
              <line class="illustration-line" x1="210" y1="154" x2="290" y2="154" />
              <circle class="illustration-status-a" cx="228" cy="34" r="3" />
              <circle class="illustration-status-b" cx="240" cy="34" r="3" />
            </svg>

            <h1 class="tagline">The team behind Atlas.</h1>
            <p class="lede">
              Two developers build and run the campus management system of PSHS-CRC,
              from the first requirement to the production server.
            </p>
          </div>
        </div>
      </aside>

      <!-- Right: content -->
      <main class="panel-content">
        <div class="content-inner">
          <section aria-labelledby="team-h">
            <h2 id="team-h" class="section-title">Developers</h2>
            <ul class="people">
              <li v-for="m in team" :key="m.name" class="person">
                <span class="monogram" aria-hidden="true">{{ m.initials }}</span>
                <div class="person-body">
                  <h3 class="person-name">{{ m.name }}</h3>
                  <p class="person-role">{{ m.role }}</p>
                  <p class="person-bio">{{ m.bio }}</p>
                  <div class="contacts">
                    <a
                      v-for="c in m.contacts"
                      :key="c.label"
                      :href="c.href"
                      :target="c.external ? '_blank' : undefined"
                      :rel="c.external ? 'noopener noreferrer' : undefined"
                      class="contact"
                    >
                      <component :is="c.icon" class="contact-icon" />
                      {{ c.label }}
                    </a>
                  </div>
                </div>
              </li>
            </ul>
          </section>

          <section aria-labelledby="about-h">
            <h2 id="about-h" class="section-title">About Atlas</h2>
            <dl class="facts">
              <div v-for="f in facts" :key="f.k" class="fact">
                <dt>{{ f.k }}</dt>
                <dd>{{ f.v }}</dd>
              </div>
            </dl>
          </section>

          <footer class="foot">
            <span>© 2026 PSHS-CRC</span>
            <span class="foot-sep" />
            <span>v{{ appVersion }}</span>
            <span class="foot-sep" />
            <a href="/" class="foot-link">Back to sign in</a>
          </footer>
        </div>
      </main>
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
  --gold:      #6FD0FF;

  --bg:        #ffffff;
  --bg-tint:   #F5F9FF;
  --border:    #e6edf5;
  --ink:       #0a1040;
  --body:      #3a4a63;
  --muted:     #64748b;

  min-height: 100vh;
  min-height: 100dvh;
  background: var(--bg);
  font-family: 'Inter', system-ui, Arial, sans-serif;
  color: var(--body);
}

.split { display: flex; min-height: 100vh; min-height: 100dvh; }

/* ── Brand panel: sticky so the content scrolls beside it ── */
.panel-brand {
  flex: 0 0 40%;
  position: sticky; top: 0;
  height: 100vh; height: 100dvh;
  overflow: hidden; isolation: isolate;
  display: flex;
}
.panel-brand-base {
  position: absolute; inset: 0; z-index: -3;
  background:
    radial-gradient(ellipse 70% 55% at 100% 100%, rgba(111,208,255,.40) 0%, transparent 70%),
    linear-gradient(160deg, #0058C4 0%, var(--blue) 50%, #0079E6 100%);
}
.panel-brand-glow {
  position: absolute; z-index: -2; pointer-events: none;
  width: 560px; height: 560px; right: -220px; top: -180px; border-radius: 50%;
  background: radial-gradient(circle, rgba(146,203,252,.22) 0%, transparent 65%);
}
.panel-brand-dotgrid {
  position: absolute; inset: 0; z-index: -1; pointer-events: none;
  background-image: radial-gradient(circle, rgba(255,255,255,.10) 1.4px, transparent 1.4px);
  background-size: 26px 26px;
  -webkit-mask-image: radial-gradient(ellipse 70% 60% at 30% 20%, #000 30%, transparent 80%);
  mask-image: radial-gradient(ellipse 70% 60% at 30% 20%, #000 30%, transparent 80%);
}
.panel-brand-inner {
  position: relative; width: 100%;
  padding: 32px 56px 64px 56px;
  display: flex; flex-direction: column;
  animation: fade-rise .5s ease-out both;
}
.brand-mark { line-height: 0; width: fit-content; }
.brand-logo { height: 46px; width: auto; }
.brand-body { margin: auto 0; max-width: 400px; }

.system-illustration { display: block; width: 300px; height: auto; margin-bottom: 30px; }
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
  font-size: 2.05rem; font-weight: 800; color: #fff;
  line-height: 1.25; letter-spacing: -.02em; margin-bottom: 16px;
}
.lede { font-size: .89rem; color: #fff; line-height: 1.75; }

/* ── Content panel ── */
.panel-content { flex: 1 1 60%; min-width: 0; background: var(--bg); }
.content-inner {
  max-width: 600px; margin: 0 auto;
  padding: 80px 48px 48px;
  display: flex; flex-direction: column; gap: 56px;
  animation: fade-rise .55s ease-out .12s both;
}

.section-title {
  font-size: 1.1rem; font-weight: 800; color: var(--ink);
  letter-spacing: -.01em; padding-bottom: 12px;
  border-bottom: 1px solid var(--border);
}

/* People */
.people { list-style: none; }
.person {
  display: flex; gap: 18px; padding: 24px 0;
  border-bottom: 1px solid var(--border);
}
.person:last-child { border-bottom: 0; }
.monogram {
  flex-shrink: 0; width: 48px; height: 48px; border-radius: 14px;
  background: var(--blue); color: #fff;
  display: flex; align-items: center; justify-content: center;
  font-size: .85rem; font-weight: 700; letter-spacing: .02em;
}
.person-body { min-width: 0; }
.person-name { font-size: 1.05rem; font-weight: 700; color: var(--ink); }
.person-role { font-size: .8rem; color: var(--blue); font-weight: 600; margin: 2px 0 10px; }
.person-bio { font-size: .86rem; line-height: 1.75; max-width: 62ch; }
.contacts { display: flex; flex-wrap: wrap; gap: 6px 18px; margin-top: 14px; }
.contact {
  display: inline-flex; align-items: center; gap: 6px;
  font-size: .78rem; font-weight: 500; color: var(--muted);
  text-decoration: none; transition: color .15s;
  overflow-wrap: anywhere;
}
.contact:hover { color: var(--blue); }
.contact:focus-visible { outline: 2px solid var(--cyan); outline-offset: 3px; border-radius: 4px; }
.contact-icon { width: 14px; height: 14px; flex-shrink: 0; }

/* Definition lists */
.facts { display: block; }
.fact {
  display: grid; grid-template-columns: 170px 1fr; gap: 16px;
  padding: 14px 0; border-bottom: 1px solid var(--border);
}
.fact:last-child { border-bottom: 0; }
.fact dt { font-size: .84rem; font-weight: 600; color: var(--ink); }
.fact dd { font-size: .84rem; line-height: 1.65; }

/* Footer */
.foot {
  display: flex; align-items: center; flex-wrap: wrap; row-gap: 8px;
  font-size: .68rem; color: #94a3b8;
}
.foot-sep { width: 1px; height: 10px; flex-shrink: 0; background: var(--border); margin: 0 10px; }
.foot-link { color: #94a3b8; text-decoration: none; transition: color .2s; }
.foot-link:hover { color: var(--blue); }
.foot-link:focus-visible { outline: 2px solid var(--cyan); outline-offset: 3px; border-radius: 4px; }

@keyframes fade-rise {
  from { opacity: 0; transform: translateY(12px); }
  to   { opacity: 1; transform: translateY(0); }
}
@media (prefers-reduced-motion: reduce) {
  .panel-brand-inner, .content-inner { animation: none; }
}

/* ── Responsive ── */
@media (max-width: 1000px) {
  .panel-brand-inner { padding: 32px 36px 56px; }
  .tagline { font-size: 1.75rem; }
  .content-inner { padding: 72px 32px 40px; }
}
@media (max-width: 860px) {
  .split { flex-direction: column; min-height: auto; }
  .panel-brand { position: relative; height: auto; flex: none; }
  .panel-brand-inner { padding: 28px 28px 48px; }
  .brand-body { margin: 40px 0 0; }
  .system-illustration { width: 260px; }
  .content-inner { padding: 48px 28px 40px; gap: 44px; }
}
@media (max-width: 480px) {
  .panel-brand-inner { padding: 24px 20px 40px; }
  .system-illustration { width: 220px; margin-bottom: 20px; }
  .tagline { font-size: 1.55rem; }
  .content-inner { padding: 40px 20px 32px; }
  .person { gap: 14px; }
  .fact { grid-template-columns: 1fr; gap: 2px; }
  .foot { flex-direction: column; align-items: flex-start; gap: 6px; }
  .foot-sep { display: none; }
}
</style>
