#!/usr/bin/env node
// Break-glass: post (or clear) a message on the public status page when the MIS itself is down
// and the admin screens cannot be used. Needs only Node and the AWS CLI with credentials that can
// write to the status bucket.
//
//   STATUS_BUCKET=... STATUS_DISTRIBUTION_ID=... node post-override.mjs \
//     --message "Atlas is down. We are working on it." --impact major --components web,signin
//   node post-override.mjs --clear
import { parseArgs } from 'node:util'
import { execFile } from 'node:child_process'
import { promisify } from 'node:util'
import { mkdtemp, writeFile, rm } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { pathToFileURL } from 'node:url'

const IMPACTS = ['minor', 'major', 'critical']
const MAX_MESSAGE = 500
const KEY = 'override.json'

export async function run(argv, deps) {
  const { values } = parseArgs({
    args: argv,
    options: {
      message: { type: 'string' },
      impact: { type: 'string' },
      components: { type: 'string' },
      clear: { type: 'boolean', default: false },
    },
  })

  if (values.clear) {
    await deps.del({ Bucket: deps.bucket, Key: KEY })
    await deps.invalidate(`/${KEY}`)
    return
  }

  const message = (values.message ?? '').trim()
  if (!message) throw new Error('--message is required and cannot be blank.')
  if (message.length > MAX_MESSAGE) throw new Error(`--message must be ${MAX_MESSAGE} characters or fewer.`)
  if (!IMPACTS.includes(values.impact)) throw new Error(`--impact must be one of: ${IMPACTS.join(', ')}.`)

  const componentIds = (values.components ?? '').split(',').map(s => s.trim()).filter(Boolean)
  const body = JSON.stringify({ message, impact: values.impact, postedAt: deps.now().toISOString(), componentIds })

  await deps.put({ Bucket: deps.bucket, Key: KEY, Body: body, ContentType: 'application/json', CacheControl: 'max-age=30' })
  await deps.invalidate(`/${KEY}`)
}

// ── Real dependencies (AWS CLI) ──────────────────────────────────────────────
// execFile with an argument array: no shell, so message text can never be interpreted as a command.
const execFileAsync = promisify(execFile)
const aws = (args) => execFileAsync('aws', args, { env: { ...process.env, AWS_DEFAULT_REGION: process.env.STATUS_BUCKET_REGION ?? 'ap-northeast-1' } })

function realDeps() {
  const bucket = process.env.STATUS_BUCKET
  if (!bucket) throw new Error('Set STATUS_BUCKET to the status bucket name.')
  const distribution = process.env.STATUS_DISTRIBUTION_ID
  return {
    bucket,
    now: () => new Date(),
    put: async ({ Bucket, Key, Body, ContentType, CacheControl }) => {
      const dir = await mkdtemp(join(tmpdir(), 'status-override-'))
      const file = join(dir, Key)
      try {
        await writeFile(file, Body)
        await aws(['s3', 'cp', file, `s3://${Bucket}/${Key}`, '--content-type', ContentType, '--cache-control', CacheControl])
      } finally {
        await rm(dir, { recursive: true, force: true })
      }
    },
    del: ({ Bucket, Key }) => aws(['s3', 'rm', `s3://${Bucket}/${Key}`]),
    invalidate: async (path) => {
      if (!distribution) { console.warn('STATUS_DISTRIBUTION_ID not set: the change appears within about 30 seconds.'); return }
      await aws(['cloudfront', 'create-invalidation', '--distribution-id', distribution, '--paths', path])
    },
  }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
  Promise.resolve()
    .then(() => run(process.argv.slice(2), realDeps()))
    .then(() => console.log('Done. The public status page updates within about 30 seconds.'))
    .catch((e) => { console.error(e.message); process.exit(1) })
}
