// Theme colours as CSS variables. Light values are the original hex colours; dark values are chosen per
// utility type, because the same shade means different things as a background, a text and a border.
import colors from 'tailwindcss/colors.js'
import plugin from 'tailwindcss/plugin.js'

const NEUTRALS = ['slate', 'gray']
const HUES = ['indigo', 'blue', 'emerald', 'green', 'red', 'amber', 'yellow', 'rose', 'purple', 'violet',
  'sky', 'orange', 'teal', 'cyan', 'pink', 'lime', 'fuchsia', 'success', 'warning', 'danger']
// The semantic scales have no 200-400/800-900 steps, so their dark shades come from the matching hue.
const RAMP = { success: 'emerald', warning: 'amber', danger: 'red' }

const PAGE = '#101113'
const CARD = '#18191C'
const NEUTRAL_DARK = {
  bg: { 50: '#1F2024', 100: '#26282C', 200: '#303338', 300: '#3F4248', 700: '#3A3D43', 800: '#34363C', 900: '#050506' },
  tx: { 900: '#F2F3F5', 800: '#E6E8EB', 700: '#D2D5DA', 600: '#B5B9C0', 500: '#9A9FA8', 400: '#868B95', 300: '#54575E', 200: '#3A3D43' },
  bd: { 50: '#222327', 100: '#292B2F', 200: '#33353A', 300: '#44474E' },
}
// How much of the hue's 500 shade goes into the card colour for each light tint.
const TINT = {
  bg: { 50: 0.10, 100: 0.18, 200: 0.28, 300: 0.42 },
  bd: { 50: 0.14, 100: 0.22, 200: 0.32, 300: 0.45 },
}
// Dark text on a light page becomes light text on a dark one.
const TEXT_SHADE = { 600: 400, 700: 300, 800: 200, 900: 100 }

// Light-theme neutrals lean slightly toward the Atlas navy, so text, borders and fills read as one family with
// the brand blue. Primary text (900) is the logo navy, never near-black. Dark values are untouched.
export const LIGHT_NEUTRAL = {
  tx: { 900: '#0A2A5E', 800: '#1B3358', 700: '#34476B', 600: '#4F6180' },
  bg: { 50: '#F6F9FD', 100: '#EBF1F8', 200: '#DAE3EE' },
  bd: { 100: '#E8EEF6', 200: '#DAE3EE', 300: '#C6D3E3' },
}

const rgb = (hex) => {
  let h = hex.slice(1)
  if (h.length === 3) h = [...h].map((c) => c + c).join('')
  return [0, 2, 4].map((i) => parseInt(h.slice(i, i + 2), 16))
}
const channels = (hex) => rgb(hex).join(' ')
const mix = (a, b, t) => rgb(a).map((v, i) => Math.round(v * t + rgb(b)[i] * (1 - t))).join(' ')

export function buildTheme(custom = {}) {
  const families = [...NEUTRALS, ...HUES]
  // Only families the project overrides are merged; reading other keys of `colors` warns about renames.
  const stock = (name) => (Object.hasOwn(Object.getOwnPropertyDescriptors(colors), name) ? colors[name] : {})
  const palette = Object.fromEntries(families.map((f) => [f, { ...stock(f), ...custom[f] }]))

  const darkValue = (kind, family, shade, hex) => {
    if (NEUTRALS.includes(family)) return channels(NEUTRAL_DARK[kind][shade] ?? hex)
    const ramp = RAMP[family] ? colors[RAMP[family]] : palette[family]
    if (kind === 'tx') return channels(ramp[TEXT_SHADE[shade]] ?? hex)
    return TINT[kind][shade] ? mix(ramp[500], CARD, TINT[kind][shade]) : channels(hex)
  }

  const light = {}
  const dark = {}
  const maps = { bg: {}, tx: {}, bd: {} }
  for (const kind of Object.keys(maps)) {
    for (const family of families) {
      maps[kind][family] = {}
      for (const [shade, hex] of Object.entries(palette[family])) {
        const name = `--${kind}-${family}-${shade}`
        light[name] = channels((NEUTRALS.includes(family) && LIGHT_NEUTRAL[kind][shade]) || hex)
        dark[name] = darkValue(kind, family, Number(shade), hex)
        maps[kind][family][shade] = `rgb(var(${name}) / <alpha-value>)`
      }
    }
  }

  light['--bg-white'] = '255 255 255'
  dark['--bg-white'] = channels(CARD)
  light['--bg-canvas'] = channels('#F4F8FC')
  dark['--bg-canvas'] = channels(PAGE)

  // A faint white (white/10 on a coloured header) is a highlight and stays white; a mostly solid one is a surface.
  const white = ({ opacityValue }) => (Number(opacityValue) < 0.5
    ? `rgb(255 255 255 / ${opacityValue})`
    : `rgb(var(--bg-white) / ${opacityValue ?? 1})`)
  const background = { ...maps.bg, white, canvas: 'rgb(var(--bg-canvas) / <alpha-value>)' }

  return {
    light,
    dark,
    extend: {
      backgroundColor: background,
      gradientColorStops: background,
      // ink and mist are the same in both themes: dark on a bright badge, light on an always-dark bar.
      textColor: { ...maps.tx, ink: '#0f172a', mist: '#cbd5e1' },
      placeholderColor: maps.tx,
      // DEFAULT is what preflight puts on every element, used by `border` and `divide-*` with no colour.
      borderColor: { ...maps.bd, DEFAULT: 'rgb(var(--bd-gray-200))' },
      ringColor: maps.bd,
    },
    plugin: plugin(({ addBase, addVariant }) => {
      addBase({ ':root, .theme-light': light })
      // Screen only, so anything printed gets the light colours.
      addBase({ '@media screen': { ':root.dark': dark } })
      // Tailwind's own `dark:` still follows the operating system; `night:` follows the in-app choice.
      addVariant('night', '@media screen { :root.dark & }')
    }),
  }
}
