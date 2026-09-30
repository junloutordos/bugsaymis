// Slicing and paced, resumable sending of upload pieces (base64 JSON — Cloudflare WAF blocks multipart).

export const PART_BYTES = 3 * 1024 * 1024

// sizes = file sizes in the confirmed order; seq is global and increasing across files.
export function planParts(sizes) {
  const parts = []
  let seq = 0
  sizes.forEach((size, fileIndex) => {
    for (let start = 0; start < size; start += PART_BYTES) {
      parts.push({ fileIndex, seq: seq++, start, end: Math.min(start + PART_BYTES, size) })
    }
  })
  return parts
}

export function isTransient(err) {
  const s = err?.response?.status
  return !s || s >= 500 || [401, 408, 419, 429].includes(s)
}

const defaultSleep = (ms) => new Promise((r) => setTimeout(r, ms))

export async function uploadParts({
  parts, send, onProgress, sleep = defaultSleep, now = () => Date.now(), minIntervalMs = 1600, retryDelays = [2000, 5000, 10000],
}) {
  let done = 0
  for (const part of parts) {
    const startedAt = now()
    for (let attempt = 0; ; attempt++) {
      try {
        await send(part)
        break
      } catch (e) {
        if (!isTransient(e) || attempt >= retryDelays.length) throw e
        await sleep(retryDelays[attempt])
      }
    }
    done++
    onProgress?.({ done, total: parts.length })
    // stay well under the server's 40 parts/minute throttle and nginx's per-IP limit
    const wait = minIntervalMs - (now() - startedAt)
    if (done < parts.length && wait > 0) await sleep(wait)
  }
}
