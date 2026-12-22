import Swal from 'sweetalert2'
import { computed, ref } from 'vue'
import { router } from '@inertiajs/vue3'

import { escapeHtml } from '@/Utils/escapeHtml'
/** Moved out of FacultyLoading/Schedules/Index.vue. */
export function useSectionWindowPopovers({ blockedSaving, filters, groupHeaderInfo, props, scheduleBlockError, singleGradeFor, viewBy }) {
    // ── Per-section, per-day Lunch popover ────────────────────────────────────────
    // Deliberately separate from the grade-wide band editor above: this writes to
    // ONE section's own lunch_start_{day}/lunch_end_{day}, never the shared
    // timetable — mirrors Section::LUNCH_OVERRIDE_COLUMNS on the backend.
    const LUNCH_OVERRIDE_SUFFIX_BY_DAY = { Monday: 'mon', Tuesday: 'tue', Wednesday: 'wed', Thursday: 'thu', Friday: 'fri' }

    const sectionLunchPopover = ref(null)
    const sectionLunchEl = ref(null)

    function openSectionLunchPopover(e, sectionId, band, day) {
      if (blockedSaving.value) return
      const suffix = LUNCH_OVERRIDE_SUFFIX_BY_DAY[day]
      const section = props.sections.find(s => s.id === sectionId)
      const grade = groupHeaderInfo(sectionId).grade_level
      const gradeDefault = props.dayConfigsByGrade?.[grade]?.[day]?.blocked?.find(b => b.type === 'LUNCH')
      const sectionOverride = (section?.[`lunch_start_${suffix}`] && section?.[`lunch_end_${suffix}`])
        ? { start: section[`lunch_start_${suffix}`].slice(0, 5), end: section[`lunch_end_${suffix}`].slice(0, 5) }
        : null
      const gradeOverride = props.lunchByGrade?.[grade]?.[day] ?? null
      const campusOverride = props.lunchCampus?.[day] ?? null
      const scope = sectionOverride ? 'section' : gradeOverride ? 'grade' : campusOverride ? 'campus' : 'section'
      const current = scope === 'section' ? sectionOverride : scope === 'grade' ? gradeOverride : campusOverride

      const W = 300, H = 260
      sectionLunchPopover.value = {
        x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
        y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
        sectionId,
        grade,
        day,
        sectionName: groupHeaderInfo(sectionId).section_name,
        scope, sectionOverride, gradeOverride, campusOverride,
        hasOverride: !!current,
        start: current?.start ?? band.start,
        end: current?.end ?? band.end,
        gradeDefaultLabel: gradeDefault ? `${gradeDefault.start}–${gradeDefault.end}` : null,
        defaultWindow: { start: band.start, end: band.end },
        saving: false,
      }
      window.addEventListener('mousedown', onWindowMouseDownSectionLunch, true)
      window.addEventListener('keydown', onSectionLunchKeydown)
    }

    function closeSectionLunchPopover() {
      sectionLunchPopover.value = null
      window.removeEventListener('mousedown', onWindowMouseDownSectionLunch, true)
      window.removeEventListener('keydown', onSectionLunchKeydown)
    }

    function onWindowMouseDownSectionLunch(e) {
      if (sectionLunchEl.value && sectionLunchEl.value.contains(e.target)) return
      closeSectionLunchPopover()
    }

    function onSectionLunchKeydown(e) {
      if (e.key === 'Escape') closeSectionLunchPopover()
    }

    function onLunchScopeChange(scope) {
      const p = sectionLunchPopover.value
      if (!p) return
      const current = scope === 'section' ? p.sectionOverride : scope === 'grade' ? p.gradeOverride : p.campusOverride
      p.start = current?.start ?? p.defaultWindow.start
      p.end = current?.end ?? p.defaultWindow.end
      p.hasOverride = !!current
    }

    async function saveSectionLunchPopover(clear = false) {
      const p = sectionLunchPopover.value
      if (!p) return
      const suffix = LUNCH_OVERRIDE_SUFFIX_BY_DAY[p.day]
      p.saving = true
      try {
        if (p.scope === 'section') {
          await axios.patch(route('faculty-loading.sections.lunch', { section: p.sectionId, day: p.day }), {
            [`lunch_start_${suffix}`]: clear ? '' : p.start,
            [`lunch_end_${suffix}`]: clear ? '' : p.end,
            academic_term_id: filters.term_id,
          })
        } else {
          const routeName = p.scope === 'grade' ? 'faculty-loading.bell-schedule.break.grade' : 'faculty-loading.bell-schedule.break.campus'
          const params = p.scope === 'grade'
            ? { type: 'lunch', grade: p.grade, day: p.day }
            : { type: 'lunch', day: p.day }
          await axios.patch(route(routeName, params), {
            start: clear ? null : p.start, end: clear ? null : p.end, academic_term_id: filters.term_id,
          })
        }
        closeSectionLunchPopover()
        await router.reload({ only: ['dayConfigsBySection', 'dayConfigsByGrade', 'sections', 'lunchByGrade', 'lunchCampus'], preserveScroll: true })
        Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
      } catch (err) {
        Swal.fire({ icon: 'error', title: 'Could not save', text: scheduleBlockError(err) })
      } finally {
        if (sectionLunchPopover.value) sectionLunchPopover.value.saving = false
      }
    }

    // ── Per-section, per-day Recess popover ───────────────────────────────────────
    // Mirrors the Lunch popover above: writes to ONE section's own
    // recess_start_{day}/recess_end_{day}, never the shared timetable — see
    // Section::RECESS_OVERRIDE_COLUMNS on the backend.
    const RECESS_OVERRIDE_SUFFIX_BY_DAY = { Monday: 'mon', Tuesday: 'tue', Wednesday: 'wed', Thursday: 'thu', Friday: 'fri' }

    const sectionRecessPopover = ref(null)
    const sectionRecessEl = ref(null)

    function openSectionRecessPopover(e, sectionId, band, day) {
      if (blockedSaving.value) return
      const suffix = RECESS_OVERRIDE_SUFFIX_BY_DAY[day]
      const section = props.sections.find(s => s.id === sectionId)
      const grade = groupHeaderInfo(sectionId).grade_level
      const gradeDefault = props.dayConfigsByGrade?.[grade]?.[day]?.blocked?.find(b => b.type === 'RECESS')
      const sectionOverride = (section?.[`recess_start_${suffix}`] && section?.[`recess_end_${suffix}`])
        ? { start: section[`recess_start_${suffix}`].slice(0, 5), end: section[`recess_end_${suffix}`].slice(0, 5) }
        : null
      const gradeOverride = props.recessByGrade?.[grade]?.[day] ?? null
      const campusOverride = props.recessCampus?.[day] ?? null
      const scope = sectionOverride ? 'section' : gradeOverride ? 'grade' : campusOverride ? 'campus' : 'section'
      const current = scope === 'section' ? sectionOverride : scope === 'grade' ? gradeOverride : campusOverride

      const W = 300, H = 260
      sectionRecessPopover.value = {
        x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
        y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
        sectionId,
        grade,
        day,
        sectionName: groupHeaderInfo(sectionId).section_name,
        scope, sectionOverride, gradeOverride, campusOverride,
        hasOverride: !!current,
        start: current?.start ?? band.start,
        end: current?.end ?? band.end,
        gradeDefaultLabel: gradeDefault ? `${gradeDefault.start}–${gradeDefault.end}` : null,
        defaultWindow: { start: band.start, end: band.end },
        saving: false,
      }
      window.addEventListener('mousedown', onWindowMouseDownSectionRecess, true)
      window.addEventListener('keydown', onSectionRecessKeydown)
    }

    function closeSectionRecessPopover() {
      sectionRecessPopover.value = null
      window.removeEventListener('mousedown', onWindowMouseDownSectionRecess, true)
      window.removeEventListener('keydown', onSectionRecessKeydown)
    }

    function onWindowMouseDownSectionRecess(e) {
      if (sectionRecessEl.value && sectionRecessEl.value.contains(e.target)) return
      closeSectionRecessPopover()
    }

    function onSectionRecessKeydown(e) {
      if (e.key === 'Escape') closeSectionRecessPopover()
    }

    function onRecessScopeChange(scope) {
      const p = sectionRecessPopover.value
      if (!p) return
      const current = scope === 'section' ? p.sectionOverride : scope === 'grade' ? p.gradeOverride : p.campusOverride
      p.start = current?.start ?? p.defaultWindow.start
      p.end = current?.end ?? p.defaultWindow.end
      p.hasOverride = !!current
    }

    async function saveSectionRecessPopover(clear = false) {
      const p = sectionRecessPopover.value
      if (!p) return
      const suffix = RECESS_OVERRIDE_SUFFIX_BY_DAY[p.day]
      p.saving = true
      try {
        if (p.scope === 'section') {
          await axios.patch(route('faculty-loading.sections.recess', { section: p.sectionId, day: p.day }), {
            [`recess_start_${suffix}`]: clear ? '' : p.start,
            [`recess_end_${suffix}`]: clear ? '' : p.end,
            academic_term_id: filters.term_id,
          })
        } else {
          const routeName = p.scope === 'grade' ? 'faculty-loading.bell-schedule.break.grade' : 'faculty-loading.bell-schedule.break.campus'
          const params = p.scope === 'grade'
            ? { type: 'recess', grade: p.grade, day: p.day }
            : { type: 'recess', day: p.day }
          await axios.patch(route(routeName, params), {
            start: clear ? null : p.start, end: clear ? null : p.end, academic_term_id: filters.term_id,
          })
        }
        closeSectionRecessPopover()
        await router.reload({ only: ['dayConfigsBySection', 'dayConfigsByGrade', 'sections', 'recessByGrade', 'recessCampus'], preserveScroll: true })
        Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
      } catch (err) {
        Swal.fire({ icon: 'error', title: 'Could not save', text: scheduleBlockError(err) })
      } finally {
        if (sectionRecessPopover.value) sectionRecessPopover.value.saving = false
      }
    }

    // ── White Space popover ───────────────────────────────────────────────────────
    // A free/flexible block with NO grade default — unlike Lunch/Recess, it may
    // not exist at all yet, so this also opens from a "+" button on the day
    // header (band === null), not just from clicking an existing band. Three
    // scopes, narrowest wins: this section only (Section::WHITE_SPACE_OVERRIDE_COLUMNS),
    // this grade (WHITE_SPACE_BY_GRADE), or campus-wide (WHITE_SPACE_CAMPUS) — see
    // SchedulingConstants::getWhiteSpaceWindow() on the backend.
    const WHITE_SPACE_SUFFIX_BY_DAY = { Monday: 'mon', Tuesday: 'tue', Wednesday: 'wed', Thursday: 'thu', Friday: 'fri' }

    const whiteSpacePopover = ref(null)
    const whiteSpaceEl = ref(null)

    const whiteSpaceHasCurrentOverride = computed(() => {
      const p = whiteSpacePopover.value
      if (!p) return false
      const current = p.scope === 'section' ? p.sectionOverride : p.scope === 'grade' ? p.gradeOverride : p.campusOverride
      return !!current
    })

    function openWhiteSpacePopover(e, groupId, band, day) {
      if (blockedSaving.value) return
      const isSectionView = viewBy.value === 'section'
      const grade = singleGradeFor(groupId)
      if (grade === null || grade === undefined) return
      const sectionId = isSectionView ? groupId : null
      const suffix = WHITE_SPACE_SUFFIX_BY_DAY[day]
      const section = sectionId ? props.sections.find(s => s.id === sectionId) : null

      const sectionOverride = (section?.[`white_space_start_${suffix}`] && section?.[`white_space_end_${suffix}`])
        ? { start: section[`white_space_start_${suffix}`].slice(0, 5), end: section[`white_space_end_${suffix}`].slice(0, 5) }
        : null
      const gradeOverride = props.whiteSpaceByGrade?.[grade]?.[day] ?? null
      const campusOverride = props.whiteSpaceCampus?.[day] ?? null

      let scope
      if (isSectionView && sectionOverride) scope = 'section'
      else if (gradeOverride) scope = 'grade'
      else if (campusOverride) scope = 'campus'
      else scope = isSectionView ? 'section' : 'grade'

      const current = scope === 'section' ? sectionOverride : scope === 'grade' ? gradeOverride : campusOverride

      const W = 320, H = 320
      whiteSpacePopover.value = {
        x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
        y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
        groupId, sectionId, grade, day,
        isSectionView,
        sectionName: isSectionView ? groupHeaderInfo(groupId).section_name : null,
        scope,
        start: current?.start ?? (band?.start ?? ''),
        end:   current?.end   ?? (band?.end   ?? ''),
        sectionOverride, gradeOverride, campusOverride,
        saving: false,
      }
      window.addEventListener('mousedown', onWindowMouseDownWhiteSpace, true)
      window.addEventListener('keydown', onWhiteSpaceKeydown)
    }

    function closeWhiteSpacePopover() {
      whiteSpacePopover.value = null
      window.removeEventListener('mousedown', onWindowMouseDownWhiteSpace, true)
      window.removeEventListener('keydown', onWhiteSpaceKeydown)
    }

    function onWindowMouseDownWhiteSpace(e) {
      if (whiteSpaceEl.value && whiteSpaceEl.value.contains(e.target)) return
      closeWhiteSpacePopover()
    }

    function onWhiteSpaceKeydown(e) {
      if (e.key === 'Escape') closeWhiteSpacePopover()
    }

    /** Switching scope shows whatever is already set at THAT scope, not the
     *  previously-selected scope's values. */
    function onWhiteSpaceScopeChange(scope) {
      const p = whiteSpacePopover.value
      if (!p) return
      const current = scope === 'section' ? p.sectionOverride : scope === 'grade' ? p.gradeOverride : p.campusOverride
      p.start = current?.start ?? ''
      p.end   = current?.end   ?? ''
    }

    async function saveWhiteSpacePopover(clear = false) {
      const p = whiteSpacePopover.value
      if (!p) return
      p.saving = true
      try {
        if (p.scope === 'section') {
          const suffix = WHITE_SPACE_SUFFIX_BY_DAY[p.day]
          await axios.patch(route('faculty-loading.sections.white-space', { section: p.sectionId, day: p.day }), {
            [`white_space_start_${suffix}`]: clear ? '' : p.start,
            [`white_space_end_${suffix}`]:   clear ? '' : p.end,
            academic_term_id: filters.term_id,
          })
        } else if (p.scope === 'grade') {
          await axios.patch(route('faculty-loading.bell-schedule.white-space.grade', { grade: p.grade, day: p.day }), {
            start: clear ? null : p.start,
            end:   clear ? null : p.end,
            academic_term_id: filters.term_id,
          })
        } else {
          await axios.patch(route('faculty-loading.bell-schedule.white-space.campus', { day: p.day }), {
            start: clear ? null : p.start,
            end:   clear ? null : p.end,
            academic_term_id: filters.term_id,
          })
        }
        closeWhiteSpacePopover()
        await router.reload({ only: ['dayConfigsBySection', 'dayConfigsByGrade', 'sections', 'whiteSpaceByGrade', 'whiteSpaceCampus'], preserveScroll: true })
        Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
      } catch (err) {
        Swal.fire({ icon: 'error', title: 'Could not save', text: scheduleBlockError(err) })
      } finally {
        if (whiteSpacePopover.value) whiteSpacePopover.value.saving = false
      }
    }

    // ── Wellness popover ───────────────────────────────────────────────────────────
    // Mirrors the White Space popover (same three scopes and merge-one-day-at-a-
    // time endpoints). A full-Wednesday grade does not inherit the campus default,
    // but this editor can deliberately add a section- or grade-scoped block.
    const WELLNESS_SUFFIX_BY_DAY = { Monday: 'mon', Tuesday: 'tue', Wednesday: 'wed', Thursday: 'thu', Friday: 'fri' }

    const wellnessPopover = ref(null)
    const wellnessEl = ref(null)

    const wellnessHasCurrentOverride = computed(() => {
      const p = wellnessPopover.value
      if (!p) return false
      const current = p.scope === 'section' ? p.sectionOverride : p.scope === 'grade' ? p.gradeOverride : p.campusOverride
      return !!current
    })

    function openWellnessPopover(e, groupId, band, day) {
      if (blockedSaving.value) return
      const isSectionView = viewBy.value === 'section'
      const grade = singleGradeFor(groupId)
      if (grade === null || grade === undefined) return

      const sectionId = isSectionView ? groupId : null
      const suffix = WELLNESS_SUFFIX_BY_DAY[day]
      const section = sectionId ? props.sections.find(s => s.id === sectionId) : null

      const sectionOverride = (section?.[`wellness_start_${suffix}`] && section?.[`wellness_end_${suffix}`])
        ? { start: section[`wellness_start_${suffix}`].slice(0, 5), end: section[`wellness_end_${suffix}`].slice(0, 5) }
        : null
      const gradeOverride = props.wellnessByGrade?.[grade]?.[day] ?? null
      const campusOverride = props.wellnessCampus?.[day] ?? null
      const isFullWednesday = day === 'Wednesday' && props.wednesdayFullGrades.includes(grade)

      let scope
      if (isSectionView && sectionOverride) scope = 'section'
      else if (gradeOverride) scope = 'grade'
      else if (isFullWednesday) scope = isSectionView ? 'section' : 'grade'
      else if (campusOverride) scope = 'campus'
      else scope = isSectionView ? 'section' : 'grade'

      const current = scope === 'section' ? sectionOverride : scope === 'grade' ? gradeOverride : campusOverride

      const W = 320, H = 320
      wellnessPopover.value = {
        x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
        y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
        groupId, sectionId, grade, day,
        isSectionView, isFullWednesday,
        sectionName: isSectionView ? groupHeaderInfo(groupId).section_name : null,
        scope,
        start: current?.start ?? (band?.start ?? ''),
        end:   current?.end   ?? (band?.end   ?? ''),
        sectionOverride, gradeOverride, campusOverride,
        saving: false,
      }
      window.addEventListener('mousedown', onWindowMouseDownWellness, true)
      window.addEventListener('keydown', onWellnessKeydown)
    }

    function closeWellnessPopover() {
      wellnessPopover.value = null
      window.removeEventListener('mousedown', onWindowMouseDownWellness, true)
      window.removeEventListener('keydown', onWellnessKeydown)
    }

    function onWindowMouseDownWellness(e) {
      if (wellnessEl.value && wellnessEl.value.contains(e.target)) return
      closeWellnessPopover()
    }

    function onWellnessKeydown(e) {
      if (e.key === 'Escape') closeWellnessPopover()
    }

    function onWellnessScopeChange(scope) {
      const p = wellnessPopover.value
      if (!p) return
      const current = scope === 'section' ? p.sectionOverride : scope === 'grade' ? p.gradeOverride : p.campusOverride
      p.start = current?.start ?? ''
      p.end   = current?.end   ?? ''
    }

    async function saveWellnessPopover(clear = false) {
      const p = wellnessPopover.value
      if (!p) return
      p.saving = true
      try {
        if (p.scope === 'section') {
          const suffix = WELLNESS_SUFFIX_BY_DAY[p.day]
          await axios.patch(route('faculty-loading.sections.wellness', { section: p.sectionId, day: p.day }), {
            [`wellness_start_${suffix}`]: clear ? '' : p.start,
            [`wellness_end_${suffix}`]:   clear ? '' : p.end,
            academic_term_id: filters.term_id,
          })
        } else if (p.scope === 'grade') {
          await axios.patch(route('faculty-loading.bell-schedule.wellness.grade', { grade: p.grade, day: p.day }), {
            start: clear ? null : p.start,
            end:   clear ? null : p.end,
            academic_term_id: filters.term_id,
          })
        } else {
          await axios.patch(route('faculty-loading.bell-schedule.wellness.campus', { day: p.day }), {
            start: clear ? null : p.start,
            end:   clear ? null : p.end,
            academic_term_id: filters.term_id,
          })
        }
        closeWellnessPopover()
        await router.reload({ only: ['dayConfigsBySection', 'dayConfigsByGrade', 'sections', 'wellnessByGrade', 'wellnessCampus'], preserveScroll: true })
        Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
      } catch (err) {
        Swal.fire({ icon: 'error', title: 'Could not save', text: scheduleBlockError(err) })
      } finally {
        if (wellnessPopover.value) wellnessPopover.value.saving = false
      }
    }

    // ── Consultation / Home Bound popover ─────────────────────────────────────────
    // Grade+day scoped override, layered on top of the shared literal bell-
    // schedule row instead of editing it directly — Tue/Wed/Thu/Fri all share ONE
    // underlying TUEFRI_730_* row, so writing to that row directly (the original
    // approach) changed all four days at once. The literal row (bellScheduleTimetables)
    // is still read for two things: prefilling when no override exists yet, and
    // checking whether a new start would overlap the previous class period (that
    // period IS still shared across days, so it can't be silently shrunk per-day —
    // see saveConsultationPopover). Mirrors SchedulingConstants::timetableKeyFor().
    function timetableKeyFor(grade, day) {
      if (day === 'Monday') {
        if (grade === 7)  return 'MONDAY_G7G8'
        if (grade === 8)  return 'MONDAY_G8'
        if (grade === 9)  return 'MONDAY_G9'
        if (grade === 10) return 'MONDAY_G9G10'
        return 'MONDAY_G11G12'
      }
      if (grade <= 8)  return 'TUEFRI_730_G7G8'
      if (grade <= 10) return 'TUEFRI_730_G9G10'
      return 'TUEFRI_730_G11G12'
    }

    const consultationPopover = ref(null)
    const consultationEl = ref(null)

    const consultationHasOverride = computed(() => !!consultationPopover.value?.hasOverride)

    function openConsultationPopover(e, groupId, day) {
      if (blockedSaving.value) return
      const grade = singleGradeFor(groupId)
      if (grade === null || grade === undefined) return

      const key = timetableKeyFor(grade, day)
      const rows = props.bellScheduleTimetables?.[key] ?? []
      const consultRow = rows.find(r => r.type === 'CONSULT')
      if (!consultRow) return

      const isSectionView = viewBy.value === 'section'
      const sectionId = isSectionView ? groupId : null
      const sectionOverride = sectionId ? props.consultationBySection?.[sectionId]?.[day] ?? null : null
      const gradeOverride = props.consultationByGrade?.[grade]?.[day] ?? null
      const campusOverride = props.consultationCampus?.[day] ?? null
      const scope = sectionOverride ? 'section' : gradeOverride ? 'grade' : campusOverride ? 'campus' : (isSectionView ? 'section' : 'grade')
      const override = scope === 'section' ? sectionOverride : scope === 'grade' ? gradeOverride : campusOverride

      const W = 300, H = 260
      consultationPopover.value = {
        x: Math.min(Math.max(e.clientX + 10, 8), window.innerWidth  - W - 8),
        y: Math.min(Math.max(e.clientY - 60, 8), window.innerHeight - H - 8),
        grade, day, key, groupId, sectionId, isSectionView,
        sectionName: isSectionView ? groupHeaderInfo(groupId).section_name : null,
        scope, sectionOverride, gradeOverride, campusOverride,
        hasOverride: !!override,
        start: override?.start ?? consultRow.start,
        end: override?.end ?? consultRow.end,
        saving: false,
      }
      window.addEventListener('mousedown', onWindowMouseDownConsultation, true)
      window.addEventListener('keydown', onConsultationKeydown)
    }

    function onConsultationScopeChange(scope) {
      const p = consultationPopover.value
      if (!p) return
      const current = scope === 'section' ? p.sectionOverride : scope === 'grade' ? p.gradeOverride : p.campusOverride
      const rows = props.bellScheduleTimetables?.[p.key] ?? []
      const fallback = rows.find(r => r.type === 'CONSULT')
      p.start = current?.start ?? fallback?.start ?? ''
      p.end = current?.end ?? fallback?.end ?? ''
      p.hasOverride = !!current
    }

    function closeConsultationPopover() {
      consultationPopover.value = null
      window.removeEventListener('mousedown', onWindowMouseDownConsultation, true)
      window.removeEventListener('keydown', onConsultationKeydown)
    }

    function onWindowMouseDownConsultation(e) {
      if (consultationEl.value && consultationEl.value.contains(e.target)) return
      closeConsultationPopover()
    }

    function onConsultationKeydown(e) {
      if (e.key === 'Escape') closeConsultationPopover()
    }

    async function saveConsultationPopover(clear = false) {
      const p = consultationPopover.value
      if (!p) return

      const confirmed = await Swal.fire({
        title: clear ? 'Reset Consultation to the shared schedule?' : 'Set Consultation?',
        html: clear
          ? `<b>${escapeHtml(p.day)}</b> for <b>Grade ${escapeHtml(p.grade)}</b> will go back to following the shared bell schedule.`
          : `Scope: <b>${escapeHtml(p.scope === 'section' ? p.sectionName : p.scope === 'grade' ? `every Grade ${p.grade} section` : 'every section campus-wide')}</b>. `
            + `The save is allowed only when the affected calendars have no plotted schedule in this time.<br><br>New time: <b>${escapeHtml(p.start)}–${escapeHtml(p.end)}</b>`,
        icon: 'warning', showCancelButton: true, confirmButtonText: clear ? 'Reset' : 'Save',
      })
      if (!confirmed.isConfirmed) return

      p.saving = true
      try {
        const routeName = p.scope === 'section'
          ? 'faculty-loading.bell-schedule.consultation.section'
          : p.scope === 'grade'
            ? 'faculty-loading.bell-schedule.consultation.grade'
            : 'faculty-loading.bell-schedule.consultation.campus'
        const params = p.scope === 'section'
          ? { section: p.sectionId, day: p.day }
          : p.scope === 'grade' ? { grade: p.grade, day: p.day } : { day: p.day }
        await axios.patch(route(routeName, params), {
          start: clear ? null : p.start,
          end:   clear ? null : p.end,
          academic_term_id: filters.term_id,
        })
        closeConsultationPopover()
        await router.reload({ only: ['dayConfigsBySection', 'dayConfigsByGrade', 'consultationBySection', 'consultationByGrade', 'consultationCampus'], preserveScroll: true })
        Swal.fire({ icon: 'success', title: 'Saved', timer: 1200, showConfirmButton: false })
      } catch (err) {
        Swal.fire({ icon: 'error', title: 'Could not save', text: scheduleBlockError(err) })
      } finally {
        if (consultationPopover.value) consultationPopover.value.saving = false
      }
    }

    return {
        sectionLunchPopover,
        sectionLunchEl,
        openSectionLunchPopover,
        closeSectionLunchPopover,
        onLunchScopeChange,
        saveSectionLunchPopover,
        sectionRecessPopover,
        sectionRecessEl,
        openSectionRecessPopover,
        closeSectionRecessPopover,
        onRecessScopeChange,
        saveSectionRecessPopover,
        whiteSpacePopover,
        whiteSpaceEl,
        whiteSpaceHasCurrentOverride,
        openWhiteSpacePopover,
        closeWhiteSpacePopover,
        onWhiteSpaceScopeChange,
        saveWhiteSpacePopover,
        wellnessPopover,
        wellnessEl,
        wellnessHasCurrentOverride,
        openWellnessPopover,
        closeWellnessPopover,
        onWellnessScopeChange,
        saveWellnessPopover,
        consultationPopover,
        consultationEl,
        consultationHasOverride,
        openConsultationPopover,
        onConsultationScopeChange,
        closeConsultationPopover,
        saveConsultationPopover,
    }
}
