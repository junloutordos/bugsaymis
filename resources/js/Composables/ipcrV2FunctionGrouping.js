// A Core/Support Function tagged to N Work Distribution Plans materializes
// into N items sharing the same employee_function_id. This groups
// items sharing that id (even when not adjacent) so a table can render the Function
// label/placeholder cells once per function (rowspan'd) instead of once
// per item — while everything else (Success Indicator, Target,
// Accomplishment, ratings, Remarks) stays rendered per item.
export function groupConsecutiveByFunction(items) {
  // Items added later (a plan tagged after the IPCR was generated) get higher ids, so they are not adjacent to
  // their function's first item. Pull every item of a function under that function's first appearance, keeping
  // the original order otherwise. Items with no function stay where they are and are never merged.
  const byFunction = new Map()
  for (const item of items) {
    const fid = item.employee_function_id
    if (fid == null) continue
    if (!byFunction.has(fid)) byFunction.set(fid, [])
    byFunction.get(fid).push(item)
  }

  const rows = []
  const placed = new Set()

  for (const item of items) {
    const fid = item.employee_function_id

    if (fid == null) {
      rows.push({ item, isFirst: true, groupSize: 1 })
      continue
    }
    if (placed.has(fid)) continue
    placed.add(fid)

    const group = byFunction.get(fid)
    group.forEach((member, j) => rows.push({ item: member, isFirst: j === 0, groupSize: group.length }))
  }

  return rows
}
