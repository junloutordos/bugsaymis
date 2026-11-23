export default {
  content: ['./index.html', './src/**/*.{vue,js}'],
  // Light by default for everyone. Dark styles stay in the components and only apply if a `dark` class is ever
  // added to <html> (a future toggle); they no longer follow the visitor's device setting.
  darkMode: 'class',
  theme: {
    extend: {
      fontFamily: { sans: ['"Public Sans Variable"', 'system-ui', '-apple-system', '"Segoe UI"', 'sans-serif'] },
      colors: {
        ink: '#0F1F3D',
        paper: '#F6F8FC',
        atlas: '#1F4FBF',
        // The logo blue (#0084F0 in atlas-logo.png), darkened just enough for white button text to reach 4.5:1.
        brand: '#0077D8',
        'brand-dark': '#0066BE',
        ok: '#1E9E6A',
        warn: '#D9951A',
        bad: '#D4463F',
        maint: '#4A7BD8',
        nodata: '#D5DCE8',
        night: '#0B1424',
        'night-raised': '#111E36',
      },
    },
  },
  plugins: [],
}
