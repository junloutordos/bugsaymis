export const DISCIPLINE_FILE_ACCEPT = '.jpg,.jpeg,.png,.webp,.heic,.heif,.pdf,.docx,.xlsx'
export const DISCIPLINE_MAX_FILE = 5 * 1024 * 1024
export const DISCIPLINE_MAX_ORIGINAL_IMAGE = 25 * 1024 * 1024
export const DISCIPLINE_MAX_FILES = 5
export const DISCIPLINE_MAX_TOTAL = 14 * 1024 * 1024
const MAX_EDGE = 2000

const IMAGE_EXT = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif']
const DOC_EXT = ['pdf', 'docx', 'xlsx']

export const formatSize = (b) => (b >= 1048576 ? (b / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(b / 1024)) + ' KB')

const extOf = (name) => name.split('.').pop().toLowerCase()

/**
 * Validates a picked file and normalises images: HEIC/WEBP/PNG/JPG are decoded, EXIF-rotated, downscaled to
 * <= 2000px and re-encoded as JPEG (also strips GPS/EXIF metadata). Documents are passed through.
 * Returns { file } or { error }.
 */
export async function prepareDisciplineFile(file) {
  const ext = extOf(file.name)
  if (![...IMAGE_EXT, ...DOC_EXT].includes(ext)) {
    return { error: `"${file.name}": allowed types are JPG, PNG, WEBP, HEIC, PDF, DOCX, XLSX.` }
  }

  if (DOC_EXT.includes(ext)) {
    if (file.size > DISCIPLINE_MAX_FILE) return { error: `"${file.name}" is ${formatSize(file.size)}; the limit is 5 MB per file.` }
    return { file }
  }

  if (file.size > DISCIPLINE_MAX_ORIGINAL_IMAGE) return { error: `"${file.name}" is too large (${formatSize(file.size)}).` }

  try {
    let blob = file
    if (ext === 'heic' || ext === 'heif') {
      const heic2any = (await import('heic2any')).default
      const out = await heic2any({ blob: file, toType: 'image/jpeg', quality: 0.9 })
      blob = Array.isArray(out) ? out[0] : out
    }
    const bmp = await createImageBitmap(blob, { imageOrientation: 'from-image' })
    const scale = Math.min(1, MAX_EDGE / Math.max(bmp.width, bmp.height))
    const canvas = document.createElement('canvas')
    canvas.width = Math.max(1, Math.round(bmp.width * scale))
    canvas.height = Math.max(1, Math.round(bmp.height * scale))
    const ctx = canvas.getContext('2d')
    ctx.fillStyle = '#fff'
    ctx.fillRect(0, 0, canvas.width, canvas.height)
    ctx.drawImage(bmp, 0, 0, canvas.width, canvas.height)
    bmp.close?.()
    const jpeg = await new Promise((res) => canvas.toBlob(res, 'image/jpeg', 0.85))
    if (!jpeg) throw new Error('encode failed')
    const out = new File([jpeg], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' })
    if (out.size > DISCIPLINE_MAX_FILE) return { error: `"${file.name}" is still ${formatSize(out.size)} after optimising; the limit is 5 MB.` }
    return { file: out }
  } catch {
    return { error: `"${file.name}" could not be read as an image. Try a JPG or PNG.` }
  }
}

export function readAsDataUri(file) {
  return new Promise((resolve, reject) => {
    const r = new FileReader()
    r.onload = () => resolve(r.result)
    r.onerror = reject
    r.readAsDataURL(file)
  })
}

export const annexLabel = (n) => {
  let out = ''
  for (; n > 0; n = Math.floor((n - 1) / 26)) out = String.fromCharCode(65 + ((n - 1) % 26)) + out
  return out
}
