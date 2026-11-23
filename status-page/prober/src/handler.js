// Lambda entrypoint (EventBridge, 1/min). Item shapes (table STATUS_TABLE):
//   minute item: pk "c#<id>", sk "<ISO minute>", status up|degraded|down|blocked, latencyMs, ttl
//   state item:  pk "state#<id>", sk "current", status, consecutiveFails, since, checkedAt, cause?
import { baseUrl, components } from './config.js'
import { runChecks } from './checks.js'
import { evaluate, initialState } from './state.js'
import { realDeps } from './real-deps.js'

const TTL_SECONDS = 120 * 86400

export function minuteStatus(result, state) {
  if (result.blocked) return 'blocked'
  if (result.ok === false) return state.status === 'major_outage' ? 'down' : 'up' // 1 bad minute is held as up
  return result.degraded || state.status === 'degraded' ? 'degraded' : 'up'
}

export async function handler() {
  const { DynamoDBClient, GetItemCommand, PutItemCommand } = await import('@aws-sdk/client-dynamodb')
  const { SSMClient, GetParameterCommand } = await import('@aws-sdk/client-ssm')
  const db = new DynamoDBClient({})
  const table = process.env.STATUS_TABLE

  const secret = (await new SSMClient({}).send(
    new GetParameterCommand({ Name: process.env.PROBE_SECRET_PARAM, WithDecryption: true }),
  )).Parameter.Value

  const results = await runChecks({ baseUrl, probeSecret: secret, components }, realDeps)

  for (const r of results) {
    const got = await db.send(new GetItemCommand({ TableName: table, Key: { pk: { S: `state#${r.id}` }, sk: { S: 'current' } } }))
    const prev = got.Item
      ? { status: got.Item.status.S, consecutiveFails: Number(got.Item.consecutiveFails.N), since: got.Item.since.S }
      : initialState(r.at)
    const next = evaluate(prev, r)
    // One log line per component that is not simply healthy, so "why is it blocked/failing" is answerable from
    // CloudWatch. Contains only the id, status codes and reason: never the probe secret or any response body.
    if (r.blocked || r.ok === false) {
      console.log(JSON.stringify({ id: r.id, blocked: r.blocked ?? false, reason: r.reason, httpStatus: r.httpStatus, ray: r.ray, cause: r.cause, status: next.status }))
    }
    const ttl = Math.floor(Date.now() / 1000) + TTL_SECONDS

    await db.send(new PutItemCommand({ TableName: table, Item: {
      pk: { S: `c#${r.id}` }, sk: { S: r.at.slice(0, 16) },
      status: { S: minuteStatus(r, next) }, latencyMs: { N: String(r.ok === true ? (r.latencyMs ?? 0) : 0) }, ttl: { N: String(ttl) },
    } }))
    await db.send(new PutItemCommand({ TableName: table, Item: {
      pk: { S: `state#${r.id}` }, sk: { S: 'current' },
      status: { S: next.status }, consecutiveFails: { N: String(next.consecutiveFails) }, since: { S: next.since }, checkedAt: { S: r.at },
      ...(next.cause ? { cause: { S: next.cause } } : {}),
    } }))
  }
}
