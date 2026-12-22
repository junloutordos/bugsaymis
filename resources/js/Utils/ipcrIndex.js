/** Pure helpers for the My IPCR list page (no Vue, so `node --test` can run them). */

const DELETABLE = ['New Target', 'Returned for Revision']
const filled = (v) => typeof v === 'string' && v.trim() !== ''

export const pickPeriodId = (openPeriods = []) =>
  (openPeriods.find((p) => p.is_current) ?? openPeriods[0])?.id ?? null

export function progressCounts(record) {
  const items = [...(record?.core_items ?? []), ...(record?.support_items ?? [])]
  return {
    total: items.length,
    targets: items.filter((i) => filled(i.target)).length,
    accomplishments: items.filter((i) => filled(i.actual_accomplishment)).length,
  }
}

export const canDelete = (record) => DELETABLE.includes(record.status) && record.period?.status !== 'closed'

export function lastUpdate(record) {
  const newest = [...(record?.status_logs ?? [])].sort((a, b) => new Date(b.created_at) - new Date(a.created_at))[0]
  return newest?.created_at ?? record?.updated_at ?? null
}
