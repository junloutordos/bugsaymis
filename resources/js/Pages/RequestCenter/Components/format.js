export const peso = (v) => (Number(v) === 0 ? 'Free' : `₱${Number(v).toLocaleString('en-PH', { minimumFractionDigits: 0, maximumFractionDigits: 2 })}`)
export const day = (d) => (d ? new Date(`${String(d).slice(0, 10)}T00:00:00`).toLocaleDateString('en-PH', { year: 'numeric', month: 'short', day: 'numeric' }) : '—')
export const stamp = (d) => (d ? new Date(d).toLocaleString('en-PH', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit', timeZone: 'Asia/Manila' }) : '')
export const CLASSES = { simple: 'simple', complex: 'complex', highly_technical: 'highly technical' }
export const statusColor = { submitted: 'slate', received: 'indigo', processing: 'indigo', ready: 'green', released: 'green', returned: 'amber', disapproved: 'red', cancelled: 'slate' }
export const input = 'w-full min-w-0 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-500/25'
export const label = 'mb-1.5 block text-xs font-semibold text-slate-600'

export const readFile = (file) => new Promise((resolve, reject) => {
  const reader = new FileReader()
  reader.onload = () => resolve({ name: file.name, data_uri: reader.result })
  reader.onerror = () => reject(reader.error)
  reader.readAsDataURL(file)
})
