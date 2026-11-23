export default {
  content: ['./index.html', './src/**/*.{vue,js}'],
  darkMode: 'media',
  theme: {
    extend: {
      fontFamily: { sans: ['"Public Sans Variable"', 'system-ui', '-apple-system', '"Segoe UI"', 'sans-serif'] },
      colors: {
        ink: '#0F1F3D',
        paper: '#F6F8FC',
        atlas: '#1F4FBF',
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
