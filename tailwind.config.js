import defaultTheme from 'tailwindcss/defaultTheme.js'
import forms from '@tailwindcss/forms'
import typography from '@tailwindcss/typography'
import { buildTheme } from './tailwind.theme.js'

const brand = {
  // Atlas brand blue scale — overrides Tailwind's stock `indigo`, anchored on the 2026 logo.
  // 500 = Logo Blue (#0088F0, the wordmark), 600 = Action Blue (#0068D6, filled buttons/links —
  // 5.3:1 against white), 900 = Navy Deep (#0A2A5E). This repaints every existing `indigo-*`
  // class (buttons, links, focus rings) app-wide without touching individual components.
  indigo: {
    50: '#EFF8FF',
    100: '#D9EEFF',
    200: '#BADFFE',
    300: '#84C8FB',
    400: '#3FA8F6',
    500: '#0088F0',
    600: '#0068D6',
    700: '#0054B0',
    800: '#093F87',
    900: '#0A2A5E',
  },
  // Stock `blue` solid shades follow the brand scale so ad-hoc blue buttons/links match the logo.
  // Tints (50-400) and 800+ stay Tailwind defaults.
  blue: {
    500: '#0088F0',
    600: '#0068D6',
    700: '#0054B0',
  },
  success: {
    50: '#ECFDF5',
    100: '#D1FAE5',
    500: '#10B981',
    600: '#059669',
    700: '#047857',
  },
  warning: {
    50: '#FFFBEB',
    100: '#FEF3C7',
    500: '#F59E0B',
    600: '#D97706',
    700: '#B45309',
  },
  danger: {
    50: '#FEF2F2',
    100: '#FEE2E2',
    500: '#EF4444',
    600: '#DC2626',
    700: '#B91C1C',
  },
}

const theme = buildTheme(brand)

/** @type {import('tailwindcss').Config} */
export default {
  content: [
    './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
    './storage/framework/views/*.php',
    './resources/views/**/*.blade.php',
    './resources/js/**/*.vue',
    './resources/js/Composables/dashboardLayouts.js',
  ],

  theme: {
    extend: {
      fontFamily: {
        // Inter is the one in-app face (body, tables, sidebar, headings)
        sans: [
          'Inter',        // Primary: clean, modern
          'system-ui',
          '-apple-system',
          'BlinkMacSystemFont',
          'Segoe UI',
          'Roboto',
          'Helvetica Neue',
          'Arial',
          'Noto Sans',
          'sans-serif',
        ],
        // In-app headings use Inter so titles, sidebar and content read as one family — apply via `font-heading`
        heading: ['Inter', ...defaultTheme.fontFamily.sans],
        // Poppins is kept for brand surfaces only (sign-in and account pages) — apply via `font-brand`
        brand: ['Poppins', ...defaultTheme.fontFamily.sans],
      },
      colors: brand,
      ...theme.extend,
      // Navy-tinted depth: one hairline-soft step for cards, a mid step for menus, deeper steps for modals.
      boxShadow: {
        sm: '0 1px 2px 0 rgba(10, 42, 94, 0.06), 0 1px 1px 0 rgba(10, 42, 94, 0.03)',
        DEFAULT: '0 1px 3px 0 rgba(10, 42, 94, 0.08), 0 1px 2px -1px rgba(10, 42, 94, 0.06)',
        md: '0 4px 10px -2px rgba(10, 42, 94, 0.08), 0 2px 4px -2px rgba(10, 42, 94, 0.05)',
        lg: '0 10px 24px -6px rgba(10, 42, 94, 0.12), 0 4px 8px -4px rgba(10, 42, 94, 0.06)',
        xl: '0 20px 40px -12px rgba(10, 42, 94, 0.16), 0 8px 16px -8px rgba(10, 42, 94, 0.08)',
        '2xl': '0 32px 64px -16px rgba(10, 42, 94, 0.24)',
      },
      borderRadius: {
        xl: '1rem',
        '2xl': '1.5rem',
      },
    },
  },

  plugins: [forms, typography, theme.plugin],

  // Base rules are dropped unless their class appears in a template; these two are set from script.
  safelist: ['dark', 'theme-light'],
}
