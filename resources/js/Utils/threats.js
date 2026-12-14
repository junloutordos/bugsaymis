// Words, colours and world geometry for the WatchTower threat view.

/** AWS Singapore, where Atlas runs. */
export const SERVERS = [1.35, 103.82]

// Rough country centres: a threat source is only ever known to its country.
const CENTRES = {
  AE: [24, 54], AR: [-34, -64], AT: [47.5, 14], AU: [-25, 134], BD: [24, 90], BE: [50.6, 4.6], BG: [42.7, 25.5], BR: [-10, -52],
  BY: [53.5, 28], CA: [56, -106], CH: [46.8, 8.2], CL: [-33, -71], CN: [35, 103], CO: [4, -73], CZ: [49.8, 15.5], DE: [51, 10],
  DK: [56, 10], EG: [27, 30], ES: [40, -4], FI: [64, 26], FR: [46, 2], GB: [54, -2], GR: [39, 22], HK: [22.3, 114.2],
  HU: [47, 19.5], ID: [-2, 118], IE: [53, -8], IL: [31.5, 34.8], IN: [22, 79], IQ: [33, 44], IR: [32, 53], IT: [42.8, 12.8],
  JP: [36, 138], KH: [12.5, 105], KP: [40, 127], KR: [36, 128], KZ: [48, 67], LA: [18, 105], LT: [55, 24], LV: [57, 25],
  MA: [32, -6], MD: [47, 29], MM: [21, 96], MN: [46, 105], MX: [23, -102], MY: [4, 102], NG: [9, 8], NL: [52.2, 5.3],
  NO: [62, 10], NZ: [-41, 174], PA: [9, -80], PE: [-10, -76], PH: [12.5, 122], PK: [30, 70], PL: [52, 19], PT: [39.5, -8],
  RO: [46, 25], RS: [44, 21], RU: [58, 70], SA: [24, 45], SC: [-4.7, 55.5], SE: [62, 15], SG: [1.35, 103.82], TH: [15, 101],
  TR: [39, 35], TW: [23.7, 121], UA: [49, 32], US: [39, -98], UZ: [41, 64], VE: [7, -66], VN: [16, 108], ZA: [-29, 24],
}

export const pointOfCountry = (code) => CENTRES[code] ?? null

/** Points along a curve from a source to a target, bulging north so lines do not lie on top of each other. */
export function arc(from, to, steps = 48) {
  const lift = Math.hypot(to[0] - from[0], to[1] - from[1]) * 0.22
  const mid = [(from[0] + to[0]) / 2 + lift, (from[1] + to[1]) / 2]

  return Array.from({ length: steps + 1 }, (_, i) => {
    const t = i / steps
    if (i === 0) return from
    if (i === steps) return to
    return [0, 1].map((k) => (1 - t) ** 2 * from[k] + 2 * (1 - t) * t * mid[k] + t ** 2 * to[k])
  })
}

const EVENTS = {
  probe: { title: 'Scanning for hidden files', action: 'Refused' },
  rate_limited: { title: 'Too many requests', action: 'Blocked by rate limit' },
  refused: { title: 'Refused requests', action: 'Refused' },
  code_failed: { title: 'Wrong sign-in code', action: 'Code rejected' },
  lockout: { title: 'Locked out after wrong codes', action: 'Sign-in paused' },
  passkey_failed: { title: 'Passkey not accepted', action: 'Rejected' },
}

export const describe = (type) => EVENTS[type] ?? { title: type, action: 'Recorded' }

/** Level of the whole board. Colour is used only for real status. */
export const LEVELS = {
  quiet: { word: 'Quiet', line: 'Nothing unusual in the last hour.', colour: '#34D399' },
  watch: { word: 'Watch', line: 'Something worth a look. Not necessarily an attack.', colour: '#FBBF24' },
  alert: { word: 'Alert', line: 'Heavy or serious activity. Check the list below.', colour: '#F87171' },
  unknown: { word: 'Partial view', line: 'A source could not be read, so this is not an all-clear.', colour: '#94A3B8' },
}

export const SEVERITY_COLOURS = { danger: '#EF4444', warn: '#F59E0B', info: '#0088F0' }
