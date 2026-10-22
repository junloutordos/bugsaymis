import { computed } from 'vue'
import { usePage } from '@inertiajs/vue3'

// The user's saved choice wins; with none, each list keeps its own default.
export function useStudentSortMode(defaultMode = 'alpha') {
  const page = usePage()
  return computed(() => page.props.auth?.user?.student_list_sort || defaultMode)
}

// Legacy rows hold "Male"/"Female" or "M"/"F".
export function sexRank(sex) {
  return String(sex ?? '').trim().charAt(0).toUpperCase() === 'M' ? 0 : 1
}

// For lists the browser orders itself: males first when mode is 'sex', otherwise 0 (leave order alone).
export function sexRankDiff(mode, a, b) {
  return mode === 'sex' ? sexRank(a?.sex) - sexRank(b?.sex) : 0
}
