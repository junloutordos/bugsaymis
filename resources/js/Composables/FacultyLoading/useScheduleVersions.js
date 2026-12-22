import Swal from 'sweetalert2'
import { computed, ref } from 'vue'
import { router, useForm } from '@inertiajs/vue3'

/** Moved out of FacultyLoading/Schedules/Index.vue. */
export function useScheduleVersions({ filters, fmtTime, isAdvisory, isMyPage, isSectionScopeLocked, isSelf, scheduleLocked }) {
    // ── Schedule Versions ────────────────────────────────────────────────────────

    const versionsModal      = ref(false)
    const versions            = ref([])
    const versionsLoading     = ref(false)
    const selectedVersionIds  = ref([])
    const compareResult       = ref(null)
    const compareLoading      = ref(false)
    const compareLabelA       = ref('')
    const compareLabelB       = ref('')
    const saveVersionModal    = ref(false)
    const versionForm = useForm({ academic_term_id: null, label: '', notes: '' })

    // ── Recently Removed (recovery for a wrongfully dropped schedule) ────────────

    const removedModal = ref(false)

    /** The "x" on a placed block — soft-removes it (backend cancels first, it's
     *  only hard-deleted the second time), so this is always recoverable from
     *  the "Removed" panel until someone explicitly deletes it permanently. */
    function onEventRemove(s) {
      if (scheduleLocked.value || !s.can_edit || isSectionScopeLocked(s.section_id ?? s.section?.id)) return
      const scienceCoreNote = s.is_science_core_section
        ? ' This is a shared Science Core slot — other sections keep their own schedule and won\'t be affected.'
        : ''
      Swal.fire({
        icon: 'warning',
        title: 'Remove this schedule?',
        text: `${s.subject?.name ?? s.subject?.code ?? 'This class'} · ${s.day_of_week} ${fmtTime(s.start_time)}–${fmtTime(s.end_time)} `
          + `will come off the calendar. You can restore it from "Removed" before it's permanently deleted.${scienceCoreNote}`,
        showCancelButton: true,
        confirmButtonText: 'Remove',
        confirmButtonColor: '#dc2626',
      }).then((res) => {
        if (!res.isConfirmed) return
        router.delete(route('faculty-loading.schedules.destroy', s.id), { preserveScroll: true })
      })
    }

    function restoreSchedule(s) {
      router.post(route('faculty-loading.schedules.restore', s.id), {}, { preserveScroll: true })
    }

    function deleteScheduleForever(s) {
      Swal.fire({
        icon: 'warning',
        title: 'Permanently delete this schedule?',
        text: 'This cannot be undone.',
        showCancelButton: true,
        confirmButtonText: 'Delete Permanently',
        confirmButtonColor: '#dc2626',
      }).then((res) => {
        if (!res.isConfirmed) return
        router.delete(route('faculty-loading.schedules.destroy', s.id), { preserveScroll: true })
      })
    }

    async function openVersions() {
      versionsModal.value = true
      compareResult.value = null
      selectedVersionIds.value = []
      await fetchVersions()
    }

    function closeVersions() {
      versionsModal.value = false
      compareResult.value = null
      selectedVersionIds.value = []
    }

    async function fetchVersions() {
      if (!filters.term_id) return
      versionsLoading.value = true
      try {
        const { data } = await axios.get(route('faculty-loading.schedules.versions.index'), {
          params: { academic_term_id: filters.term_id },
        })
        versions.value = data
      } finally {
        versionsLoading.value = false
      }
    }

    function submitVersion() {
      versionForm.academic_term_id = filters.term_id
      versionForm.post(route('faculty-loading.schedules.versions.store'), {
        preserveScroll: true,
        onSuccess: async () => {
          saveVersionModal.value = false
          versionForm.reset()
          await fetchVersions()
        },
      })
    }

    function toggleVersionSelect(id) {
      const i = selectedVersionIds.value.indexOf(id)
      if (i !== -1) {
        selectedVersionIds.value.splice(i, 1)
        return
      }
      if (selectedVersionIds.value.length >= 2) {
        selectedVersionIds.value.shift()
      }
      selectedVersionIds.value.push(id)
    }

    async function runCompare(versionAId, versionBId, labelA, labelB) {
      compareLoading.value = true
      compareResult.value = null
      try {
        const { data } = await axios.post(route('faculty-loading.schedules.versions.compare'), {
          academic_term_id: filters.term_id,
          version_a_id: versionAId,
          version_b_id: versionBId,
        })
        compareResult.value = data
        compareLabelA.value = labelA
        compareLabelB.value = labelB
      } finally {
        compareLoading.value = false
      }
    }

    function compareVersion(v) {
      selectedVersionIds.value = [v.id]
      runCompare(v.id, null, v.label, 'Current (live)')
    }

    function compareSelected() {
      if (selectedVersionIds.value.length !== 2) return
      const [aId, bId] = selectedVersionIds.value
      const a = versions.value.find((v) => v.id === aId)
      const b = versions.value.find((v) => v.id === bId)
      runCompare(aId, bId, a?.label ?? 'A', b?.label ?? 'B')
    }

    function restoreVersion(v) {
      Swal.fire({
        icon: 'warning',
        titleText: `Restore "${v.label}"?`,
        text: 'This replaces the current tentative schedule with this version. Any changes since not saved in a version will be lost.',
        showCancelButton: true,
        confirmButtonText: 'Restore',
        confirmButtonColor: '#dc2626',
      }).then((res) => {
        if (!res.isConfirmed) return
        router.post(route('faculty-loading.schedules.versions.restore', v.id), {}, {
          preserveScroll: true,
          onSuccess: () => { closeVersions(); router.reload({ only: ['schedules'] }) },
        })
      })
    }

    function deleteVersion(v) {
      Swal.fire({
        icon: 'warning',
        titleText: `Delete "${v.label}"?`,
        text: 'This only removes the saved checkpoint — it does not change the live schedule.',
        showCancelButton: true,
        confirmButtonText: 'Delete',
        confirmButtonColor: '#dc2626',
      }).then((res) => {
        if (!res.isConfirmed) return
        router.delete(route('faculty-loading.schedules.versions.destroy', v.id), {
          preserveScroll: true,
          onSuccess: fetchVersions,
        })
      })
    }

    function swapStatusLabel(status) {
      return ({ pending: 'Pending', recommended: 'Reviewed', pending_ocd: 'Pending OCD', applied: 'Applied', declined: 'Declined', cancelled: 'Cancelled' })[status] ?? status
    }

    function swapStatusClass(status) {
      if (status === 'applied') return 'text-emerald-700'
      if (status === 'pending_ocd' || status === 'pending') return 'text-amber-700'
      if (status === 'declined' || status === 'cancelled') return 'text-red-600'
      return 'text-slate-600'
    }

    const pageTitle = computed(() =>
      isMyPage.value ? 'My Faculty Schedule' : (isSelf.value ? 'My Schedule' : (isAdvisory.value ? 'Section Schedules' : 'Class Schedules')))
    const pageSubtitle = computed(() =>
      isAdvisory.value
        ? 'Read-only schedules for your assigned advisory sections'
        : scheduleLocked.value
        ? 'Official term schedule — editing is locked during or after OCD approval'
        : isMyPage.value
        ? 'Your weekly timetable — plotted classes are view-only; click a free slot to add your own blocks'
        : (isSelf.value
            ? 'Your weekly timetable — add non-teaching blocks to your free time'
            : 'Weekly timetable by section — click any empty slot to add'))

    const NON_TEACHING_CATEGORIES = [
      { value: 'consultation', label: 'Consultation Hours' },
      { value: 'research',     label: 'Research Block' },
      { value: 'advising',     label: 'Student Advising' },
      { value: 'office_hours', label: 'Office Hours' },
      { value: 'meeting',      label: 'Meeting' },
      // Section-activity vocabulary — non-class entries plotted on a section's
      // calendar (usually section-wide, i.e. no faculty).
      { value: 'exam',         label: 'Exam' },
      { value: 'assembly',     label: 'Assembly' },
      { value: 'homeroom',     label: 'Homeroom' },
      { value: 'club_org',     label: 'Club / Org Time' },
      { value: 'event',        label: 'School Event' },
      { value: 'activity',     label: 'Activity' },
      { value: 'other',        label: 'Other' },
    ]

    return {
        versionsModal,
        versions,
        versionsLoading,
        selectedVersionIds,
        compareResult,
        compareLoading,
        compareLabelA,
        compareLabelB,
        saveVersionModal,
        versionForm,
        removedModal,
        onEventRemove,
        restoreSchedule,
        deleteScheduleForever,
        openVersions,
        closeVersions,
        submitVersion,
        toggleVersionSelect,
        compareVersion,
        compareSelected,
        restoreVersion,
        deleteVersion,
        swapStatusLabel,
        swapStatusClass,
        pageTitle,
        pageSubtitle,
        NON_TEACHING_CATEGORIES,
    }
}
