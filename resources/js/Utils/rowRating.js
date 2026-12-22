// What the rating workspace shows before the server has its say. Mirrors App\Services\IPCRV2\Rating\RowScoring.

export function previewAverage(row, scores, naColumns) {
  const columns = row.columns.filter((c) => !row.plan_off.includes(c.key) && !naColumns.includes(c.key))
  let total = 0
  let weights = 0
  for (const column of columns) {
    const score = column.key === 'quality' && row.student_eval ? row.student_eval.value : scores[column.key]
    if (score === null || score === undefined) return null
    total += Number(score) * column.weight
    weights += column.weight
  }
  return weights ? Math.round((total / weights) * 100) / 100 : null
}

export function progress(rows) {
  return { done: rows.filter((r) => r.state !== 'open').length, total: rows.length }
}

export function groupRows(rows, by) {
  const groups = new Map()
  for (const row of rows) {
    const key = by === 'person' ? `p${row.person.id}` : `t${row.target ?? row.label}`
    if (!groups.has(key)) groups.set(key, { key, title: by === 'person' ? row.person.name : (row.target ?? row.label), rows: [] })
    groups.get(key).rows.push(row)
  }
  const list = [...groups.values()]
  if (by === 'target') list.forEach((g) => g.rows.sort((a, b) => a.person.name.localeCompare(b.person.name)))
  return list.sort((a, b) => a.title.localeCompare(b.title))
}

// What a rater has typed but not saved, kept outside the row so regrouping the list does not lose it. It starts over
// when the row's saved values change.
export function draftFor(store, row) {
  const key = `${row.type}-${row.id}`
  const saved = JSON.stringify([row.columns.map((c) => c.score), row.na_columns, row.remarks])
  if (store[key]?.saved !== saved) {
    store[key] = {
      saved,
      scores: Object.fromEntries(row.columns.map((c) => [c.key, c.score])),
      naColumns: [...row.na_columns],
      remarks: row.remarks ?? '',
      askingNa: false,
      naReason: '',
    }
  }
  return store[key]
}

export function sentBackTitle(isOwner, actorName, employeeName) {
  const to = isOwner ? 'you' : (employeeName || 'the employee')
  return `Sent back to ${to}${actorName ? ` by ${actorName}` : ''}`
}
