import { usePage } from '@inertiajs/vue3'

// Sidebar route name -> shared Inertia prop that carries its pending count.
const BADGE_PROPS = {
  'consultations.index': 'consultationsNotificationCount',
  'jobrequests.index': 'itJobRequestsNotificationCount',
  'vehicle-requests.index': 'vehicleRequestsNotificationCount',
  'gatepass.index': 'gatepassNotificationCount',
  'messengerial.index': 'messengerialRequestsNotificationCount',
  'facility-requests.index': 'facilityRequestsNotificationCount',
  'service-requests.index': 'serviceRequestsNotificationCount',
  'work-requests.index': 'workRequestsNotificationCount',
  'library.borrowings.index': 'borrowingsOverdueCount',
  'document-tracking.index': 'documentTrackingNotificationCount',
  'software-requests.index': 'softwareRequestMineCount',
  'software-requests.manage.queue': 'softwareRequestQueueCount',
  'error-reports.index': 'errorReportQueueCount',
  'approvals.inbox': 'approvalInboxCount',
  'alp.seaap.*': 'alpSeaapPendingCount',
  'homeroom-attendance.signatures.index': 'admissionSlipSignCount',
}

const toBadgeInt = (val) => {
  const n = parseInt(val, 10)
  return isNaN(n) || n < 0 ? 0 : n
}

export function useNavBadges(chatUnreadCount) {
  const page = usePage()

  const getBadge = (item) => {
    const rn = item?.routeName || null
    // Chat badge is available to all roles.
    if (rn === 'chat.index') return toBadgeInt(chatUnreadCount.value)
    const prop = BADGE_PROPS[rn]
    return prop ? toBadgeInt(page.props[prop]) : 0
  }

  // Sum of a group's children, capped at 99.
  const getGroupBadge = (item) => {
    if (!item.children?.length) return 0
    return Math.min(item.children.reduce((sum, child) => sum + getBadge(child), 0), 99)
  }

  return { getBadge, getGroupBadge }
}
