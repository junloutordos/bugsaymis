// Lambda entrypoint (EventBridge, 1/min, runs after the prober). AWS SDK v3 is provided by the Node runtime.
// Reads: minute items for TODAY only, rollup items for past days, state items.
// Writes: status.json to S3, today's rollup item (pk "d#<id>", sk "<YYYY-MM-DD>").
import { runAggregation } from './aggregate.js'

const COMPONENTS = JSON.parse(process.env.STATUS_COMPONENTS) // [{id,name,group}] copied from prober config by infra

export async function handler() {
  const { DynamoDBClient, QueryCommand, BatchGetItemCommand, PutItemCommand } = await import('@aws-sdk/client-dynamodb')
  const { S3Client, PutObjectCommand, GetObjectCommand } = await import('@aws-sdk/client-s3')
  const db = new DynamoDBClient({})
  const s3 = new S3Client({})
  const table = process.env.STATUS_TABLE
  const bucket = process.env.STATUS_BUCKET

  const query = async (pk, from, to) => (await db.send(new QueryCommand({
    TableName: table,
    KeyConditionExpression: 'pk = :pk AND sk BETWEEN :a AND :b',
    ExpressionAttributeValues: { ':pk': { S: pk }, ':a': { S: from }, ':b': { S: to } },
  }))).Items ?? []

  // incidents.json is written by the MIS; absent until the first incident or maintenance is posted.
  const readIncidentsDoc = async () => {
    try {
      const obj = await s3.send(new GetObjectCommand({ Bucket: bucket, Key: 'incidents.json' }))
      return JSON.parse(await obj.Body.transformToString())
    } catch (e) {
      // Without s3:ListBucket a missing key answers AccessDenied, not NoSuchKey: both mean "not published yet".
      if (e.name === 'NoSuchKey' || e.name === 'AccessDenied') return null
      throw e
    }
  }

  await runAggregation({
    components: COMPONENTS,
    now: () => new Date(),

    readStates: async () => {
      const res = await db.send(new BatchGetItemCommand({ RequestItems: { [table]: {
        Keys: COMPONENTS.map(c => ({ pk: { S: `state#${c.id}` }, sk: { S: 'current' } })),
      } } }))
      return Object.fromEntries((res.Responses?.[table] ?? []).map(i => [i.pk.S.slice(6), { status: i.status.S, checkedAt: i.checkedAt?.S }]))
    },

    // Manila day = previous UTC day 16:00 .. this UTC day 15:59 (minute sk is "YYYY-MM-DDTHH:MM" UTC)
    readTodayMinutes: async (id, today) => {
      const start = new Date(Date.parse(`${today}T00:00:00Z`) - 8 * 3600 * 1000).toISOString().slice(0, 16)
      const end = new Date(Date.parse(`${today}T00:00:00Z`) + 16 * 3600 * 1000 - 60000).toISOString().slice(0, 16)
      return (await query(`c#${id}`, start, end)).map(i => ({ ts: `${i.sk.S}:00.000Z`, status: i.status.S }))
    },

    readRollups: async (id) =>
      (await query(`d#${id}`, '2000-01-01', '2999-12-31')).map(i => ({ date: i.sk.S, uptime: i.uptime ? Number(i.uptime.N) : null, state: i.state.S })),

    readLatency: async (id) => {
      const from = new Date(Date.now() - 24 * 3600 * 1000).toISOString().slice(0, 16)
      const items = await query(`c#${id}`, from, '9999')
      // Only healthy HTTP checks carry a latency (> 0); outages and probe-kind components would draw false dips to 0.
      return items.filter(i => Number(i.latencyMs.N) > 0).filter((_, i) => i % 5 === 0).map(i => ({ t: `${i.sk.S}:00.000Z`, ms: Number(i.latencyMs.N) }))
    },

    readMaintenances: async () => {
      const json = await readIncidentsDoc()
      return (json?.maintenances ?? []).map(m => ({ startsAt: m.startsAt, endsAt: m.endsAt, componentIds: m.componentIds ?? [] }))
    },

    readIncidents: async () => (await readIncidentsDoc())?.incidents ?? null,
    baseUrl: process.env.STATUS_PUBLIC_URL,
    putFeed: (xml) => s3.send(new PutObjectCommand({
      Bucket: bucket, Key: 'feed.xml', Body: xml, ContentType: 'application/atom+xml; charset=utf-8', CacheControl: 'max-age=60',
    })),

    writeRollup: (id, day) => db.send(new PutItemCommand({ TableName: table, Item: {
      pk: { S: `d#${id}` }, sk: { S: day.date }, state: { S: day.state },
      ...(day.uptime === null ? {} : { uptime: { N: String(day.uptime) } }),
    } })),

    putStatus: (json) => s3.send(new PutObjectCommand({
      Bucket: bucket, Key: 'status.json', Body: JSON.stringify(json),
      ContentType: 'application/json', CacheControl: 'max-age=30',
    })),
  })
}
