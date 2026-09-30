import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'

// Sidebar children that open a date-range modal instead of navigating.
// One entry per route name; the layout renders a single ReportDateRangeModal.
const openTab = (url) => window.open(url, '_blank')

const consultationLog = {
  title: 'Consultation Log Generation',
  action: 'Generate Graph',
  withType: true,
  typeFor: (routeName) => (String(routeName).includes('employee') ? 'employee' : 'student'),
  // Route is chosen from the type the user confirms in the modal, not the menu item.
  submit: ({ start, end, type }) => {
    const base = type === 'employee' ? 'consultations.employee.log.print' : 'consultations.log.print'
    openTab(`${route(base)}?start=${start}&end=${end}&type=${type}`)
  },
}

const REPORTS = {
  'consultations.log.print': consultationLog,
  'consultations.employee.log.print': consultationLog,
  'library.statistics.report': {
    title: 'Library Statistic Report',
    submit: ({ start, end }) => openTab(`${route('library.statistics.report')}?start=${start}&end=${end}`),
  },
  'health.statistics.report': {
    title: 'Statistics Report',
    submit: ({ start, end }) => {
      try {
        openTab(`${route('health.statistics.report')}?start=${start}&end=${end}&autoprint=1`)
      } catch {
        console.warn('health.statistics.report route not defined yet')
      }
    },
  },
  'hr.attendance.index': {
    title: 'Attendance Logs',
    action: 'View',
    submit: ({ start, end }) => router.get(route('hr.attendance.index'), { start, end }),
  },
}

export const isReportModalRoute = (routeName) => routeName in REPORTS

export function useReportModals() {
  const activeRoute = ref(null)
  const config = computed(() => REPORTS[activeRoute.value] ?? null)

  const open = (routeName) => { activeRoute.value = routeName }
  const close = () => { activeRoute.value = null }
  const submit = (payload) => {
    config.value?.submit(payload)
    close()
  }

  return {
    show: computed(() => config.value !== null),
    title: computed(() => config.value?.title ?? ''),
    action: computed(() => config.value?.action),
    withType: computed(() => config.value?.withType ?? false),
    typeValue: computed(() => config.value?.typeFor?.(activeRoute.value) ?? 'student'),
    open,
    close,
    submit,
  }
}
