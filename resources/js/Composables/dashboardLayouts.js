// The shape of each module dashboard, so its loading placeholder matches the page that arrives.
// Grid classes are copied from the pages; change a page's layout and change its entry here.
// Heights are pixels. This file is listed in tailwind.config.js so its classes are built.

const head = (title, { hero = true, sub = true, actions = 0 } = {}) => ({ type: 'head', title, hero, sub, actions })
const tiles = (grid, count, height) => ({ type: 'tiles', grid, count, height })
// head: 0 = no header bar, 53 = title, 73 = title and subtitle. body: the rest of the card.
const card = (head, body, span = '') => ({ head, body, span })
const row = (grid, ...cards) => ({ type: 'row', grid, cards })
const one = (head, body) => row('grid grid-cols-1', card(head, body))
const heading = (divided = false) => ({ type: 'heading', divided })

const layout = (...blocks) => ({ wrap: 'space-y-6', blocks })

const hrSection = [
  heading(),
  tiles('grid grid-cols-2 sm:grid-cols-4 gap-3', 4, 131),
  row('grid grid-cols-1 lg:grid-cols-3 gap-4', card(53, 260), card(53, 260, 'lg:col-span-2')),
]

export const DASHBOARD_LAYOUTS = {
  '/cid/dashboard': {
    wrap: '',
    blocks: [
      head('CID Dashboard', { actions: 1 }),
      tiles('mb-6 grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-5 gap-4', 5, 114),
      row('mb-6 grid grid-cols-1 lg:grid-cols-3 gap-4', card(0, 629, 'lg:col-span-2'), card(0, 629)),
      row('grid grid-cols-1 lg:grid-cols-3 gap-4', card(73, 232), card(53, 232), card(53, 232)),
    ],
  },
  '/ppmp/dashboard': layout(
    head('Procurement Planning Overview', { sub: false, actions: 1 }),
    tiles('grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4', 4, 109),
    row('grid grid-cols-1 lg:grid-cols-2 gap-4', card(53, 116), card(53, 116)),
    one(0, 301),
  ),
  '/request-center/dashboard': {
    wrap: '',
    blocks: [
      head('ARTA service dashboard', { hero: false, actions: 1 }),
      tiles('grid gap-4 sm:grid-cols-2 xl:grid-cols-5', 5, 150),
      row('mt-4 grid gap-4 xl:grid-cols-2', card(0, 298), card(0, 298), card(0, 298), card(0, 298)),
    ],
  },
  '/faculty-loading/ai-dashboard': layout(
    head('AI Optimization Dashboard', { hero: false }),
    tiles('grid grid-cols-2 sm:grid-cols-4 gap-3', 4, 92),
    row('grid grid-cols-1 lg:grid-cols-2 gap-5', card(73, 177), card(73, 177)),
    one(53, 171),
    row('grid grid-cols-1 sm:grid-cols-3 gap-4', card(0, 144), card(0, 144), card(0, 144)),
  ),
  '/science-lab': layout(
    head('Laboratory Management', { actions: 2 }),
    tiles('grid gap-4 sm:grid-cols-2', 2, 98),
    one(53, 175),
    row('grid gap-6 lg:grid-cols-2', card(53, 435), card(53, 140)),
    one(53, 232),
  ),
  '/library/dashboard': layout(
    head('Library Dashboard', { hero: false, actions: 1 }),
    tiles('grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6', 6, 109),
    one(0, 380),
    row('grid grid-cols-1 gap-6 xl:grid-cols-3', card(0, 298, 'xl:col-span-2'), card(0, 298)),
    row('grid grid-cols-1 gap-6 xl:grid-cols-3', card(0, 575, 'xl:col-span-2'), card(0, 575)),
    row('grid grid-cols-1 gap-6 xl:grid-cols-3', card(0, 363, 'xl:col-span-2'), card(0, 363)),
  ),
  '/rewards/dashboard': layout(
    head('Rewards & Recognition (PRAISE)', { sub: false, actions: 1 }),
    tiles('grid grid-cols-2 gap-4 sm:grid-cols-4 lg:grid-cols-7', 7, 86),
    row('grid grid-cols-1 gap-6 lg:grid-cols-2', card(53, 218), card(53, 218)),
    tiles('grid grid-cols-2 gap-4 sm:grid-cols-4', 4, 66),
  ),
  '/executive-dashboard': {
    wrap: 'space-y-5',
    blocks: [
      { type: 'strip', height: 86 },
      { type: 'strip', height: 46 },
      tiles('grid grid-cols-2 md:grid-cols-3 xl:grid-cols-6 gap-3', 6, 113),
      row('grid grid-cols-1 xl:grid-cols-2 gap-5', card(73, 297), card(73, 297), card(73, 333), card(73, 333), card(73, 297), card(73, 297), card(73, 293), card(73, 293)),
    ],
  },
  '/general-services/dashboard': layout(
    head('General Services Dashboard', { actions: 2 }),
    tiles('grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-4', 4, 124),
    row('grid grid-cols-1 gap-5 xl:grid-cols-3', card(73, 328, 'xl:col-span-2'), card(73, 328)),
    row('grid grid-cols-1 gap-5 xl:grid-cols-2', card(73, 328), card(73, 328)),
    row('grid grid-cols-1 gap-5 xl:grid-cols-2', card(0, 501), card(0, 501)),
    one(0, 614),
  ),
  '/atlas/modules': {
    wrap: '',
    blocks: [
      head('Atlas Module Monitor', { actions: 1 }),
      { type: 'strip', height: 77, class: 'mb-6' },
      { type: 'strip', height: 195, class: 'mb-6' },
      { type: 'toolbar', class: 'mb-4' },
      row('grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3', ...Array.from({ length: 6 }, () => card(0, 200))),
    ],
  },
  '/error-reports/dashboard': layout(
    head('Error Reports Dashboard', { hero: false }),
    { type: 'strip', height: 66 },
    tiles('grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3', 6, 72),
    row('grid grid-cols-1 lg:grid-cols-3 gap-4', card(0, 324, 'lg:col-span-2'), card(0, 324)),
    row('grid grid-cols-1 lg:grid-cols-2 gap-4', card(0, 292), card(0, 292)),
    row('grid grid-cols-1 lg:grid-cols-2 gap-4', card(0, 204), card(0, 204)),
  ),
  '/travel/dashboard': layout(
    head('Travel Dashboard', { actions: 1 }),
    tiles('grid gap-4 sm:grid-cols-2 xl:grid-cols-4', 4, 88),
    row('grid gap-6 xl:grid-cols-2', card(53, 212), card(53, 212)),
    one(53, 70),
  ),
  '/csm/dashboard': layout(
    head('Client Satisfaction Dashboard', { actions: 2 }),
    tiles('grid grid-cols-2 lg:grid-cols-4 gap-3 [&>*:nth-child(5)]:col-span-2 lg:[&>*:nth-child(5)]:col-span-1', 5, 106),
    row('grid grid-cols-1 lg:grid-cols-3 gap-4', card(53, 240), card(53, 240, 'lg:col-span-2')),
    row('grid grid-cols-1 lg:grid-cols-2 gap-4', card(73, 389), card(53, 389)),
    one(53, 220),
  ),
  '/mis/dashboard': layout(
    head('MIS Analytics Dashboard', { actions: 1 }),
    tiles('grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-3', 6, 131),
    row('grid grid-cols-1 lg:grid-cols-2 gap-4', card(53, 280), card(53, 280)),
    row('grid grid-cols-1 lg:grid-cols-2 gap-4', card(53, 300), card(73, 280)),
    one(53, 179),
    one(53, 224),
  ),
  '/guidance/dashboard': layout(
    head('Guidance Dashboard'),
    { type: 'strip', height: 32 },
    { type: 'strip', height: 62 },
    tiles('grid grid-cols-2 lg:grid-cols-4 gap-4', 4, 96),
    row('grid grid-cols-1 lg:grid-cols-2 gap-4', card(0, 260), card(0, 260)),
    one(0, 256),
    one(53, 133),
    row('grid grid-cols-1 lg:grid-cols-2 gap-4', card(53, 117), card(53, 117)),
    one(53, 188),
    { type: 'strip', height: 121 },
  ),
  '/hr/dashboard': {
    wrap: 'space-y-8',
    blocks: [
      head('HR Dashboard'),
      { type: 'section', blocks: [...hrSection, row('grid grid-cols-1 lg:grid-cols-2 gap-4', card(0, 92), card(0, 92))] },
      { type: 'section', divided: true, blocks: hrSection },
    ],
  },
  '/atlas-sentinel/health-dashboard': layout(
    head('Atlas Sentinel Health Dashboard'),
    { type: 'table', rows: 13 },
  ),
  '/rh/dashboard': layout(
    head('Residence Hall Dashboard', { sub: false, actions: 1 }),
    row('grid grid-cols-1 md:grid-cols-2 gap-4', card(0, 280), card(0, 280)),
    tiles('grid grid-cols-2 sm:grid-cols-4 gap-3', 4, 80),
    { type: 'table', rows: 5 },
  ),
  '/hr/wfh': {
    wrap: 'mx-auto max-w-2xl space-y-6',
    blocks: [head('Work From Home'), one(53, 216), { type: 'toolbar' }, one(53, 226), { type: 'strip', height: 78 }],
  },
  '/hr/online-punch': {
    wrap: 'mx-auto max-w-2xl space-y-6',
    blocks: [head('Online Time Punches', { hero: false }), one(53, 276)],
  },
  '/student-portal/dashboard': layout(
    { type: 'greeting' },
    // "Needs your attention"; its place is taken by a thank-you banner once everything is done
    { type: 'strip', height: 125 },
    { ...tiles('grid grid-cols-2 gap-3 lg:grid-cols-4', 8, 122), label: true },
    one(0, 338),
  ),
}
