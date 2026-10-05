const MONEY = { minimumFractionDigits: 2, maximumFractionDigits: 2 }

export const NUMERIC_FORMATS = ['int', 'decimal', 'money', 'minutes']

export function formatReportValue(value, format) {
  if (value === null || value === undefined || value === '') return '—'
  switch (format) {
    case 'int':
    case 'minutes':
      return Math.round(Number(value)).toLocaleString('en-PH')
    case 'decimal':
      return Number(value).toLocaleString('en-PH', MONEY)
    case 'money':
      return '₱' + Number(value).toLocaleString('en-PH', MONEY)
    case 'date': {
      const v = String(value)
      const d = new Date(v.length === 10 ? v + 'T00:00:00' : v)
      return isNaN(d) ? v : d.toLocaleDateString('en-PH', { year: 'numeric', month: 'long', day: 'numeric' })
    }
    default:
      return String(value)
  }
}
