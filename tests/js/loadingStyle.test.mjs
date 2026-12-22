import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import { test } from 'node:test'
import { fileURLToPath } from 'node:url'

const root = fileURLToPath(new URL('../../resources/js/', import.meta.url))
const files = readdirSync(root, { recursive: true })
  .filter((f) => f.endsWith('.vue'))
  .map((f) => [f.replaceAll('\\', '/'), readFileSync(root + f, 'utf8')])

// Pulses that report a status or progress, not a placeholder for content
const STATUS_PULSES = [
  'Components/Calendar/CalendarToolbar.vue', 'Components/Sos/SosResponderAlertModal.vue', 'Pages/RoomTapConfirm.vue',
  'Pages/GadData/Index.vue', 'Pages/HomeroomAttendance/AdmissionSlips/Index.vue', 'Pages/Chat/Index.vue',
  'Pages/Recruitment/Public/TrackApplication.vue', 'Pages/HR/DTR/Show.vue', 'Pages/HR/DTR/My.vue',
  'Pages/Sos/CommandCenter.vue', 'Pages/HumanResource/OnlinePunch/Dashboard.vue', 'Pages/HumanResource/WFH/Dashboard.vue',
]

test('placeholders use the shared skeleton, not their own pulse', () => {
  const offenders = files.filter(([f, s]) => s.includes('animate-pulse') && !STATUS_PULSES.includes(f)).map(([f]) => f)
  assert.deepEqual(offenders, [])
})

test('a waiting panel shows a skeleton, not "Loading…" text', () => {
  const panel = /<(div|p|span)\b(?:[^>"]|"[^"]*")*\bv-(?:if|else-if|else)\b(?:[^>"]|"[^"]*")*>(?:\s*<svg[\s\S]*?<\/svg>)?\s*Loading[^<{]{0,40}(?:…|\.\.\.)\s*<\/\1>/
  // Small hints inside a form or above content that is already on screen
  const inline = ['Pages/FacultyLoading/ResearchAdvisories/Index.vue', 'Pages/PerformanceManagement/Committees/Show.vue',
    'Pages/GeneralServices/Dashboard.vue', 'Components/OrgUnitSelect.vue',
    'Pages/DocumentTracking/Show.vue', // names where the file is coming from
    'Pages/ServiceRequests/FADApproval.vue', 'Pages/ServiceRequests/DivisionChiefApproval.vue',
    'Pages/FacilityRequests/OCDApproval.vue', 'Pages/FacilityRequests/FADApproval.vue', 'Pages/FacilityRequests/DivisionChiefApproval.vue',
    'Pages/VehicleRequests/FADApproval.vue', 'Pages/VehicleRequests/OCDApproval.vue', 'Pages/VehicleRequests/DivisionChiefApproval.vue']
  const offenders = files.filter(([f, s]) => panel.test(s) && !inline.includes(f)).map(([f]) => f)
  assert.deepEqual(offenders, [])
})
