# Dyna realtime voice: what to create in AWS and Cloudflare

Nothing here has been applied. Do it in this order, and stop after the prototype gate (step 0) if Nova does not handle
Filipino speech well enough.

0. **Prototype gate (before relying on voice).** Checked on 2026-11-15 with the AWS CLI: Amazon Nova 2 Sonic
   (`amazon.nova-2-sonic-v1:0`) is ACTIVE in ap-northeast-1 (Tokyo, the closest region that has it), on-demand, and your
   account is already AUTHORIZED for it, so no console step is needed. What is still open is the language test: try 10
   real staff phrases, including Taglish and Filipino names and places, and decide go / no-go.
1. **Run `bash apply.sh`** (a dry run that prints every step with your real IDs), then `bash apply.sh --apply` to create:
   the ECR repo, log group, task role (Bedrock invoke on Nova 2 Sonic only), the random shared secret in SSM
   (`/crcmis/prod/DYNA_REALTIME_SECRET`), a security group (8090 from the load balancer only), the target group and the
   `/dyna-ws*` listener rule, the image, the Fargate service, and a new revision of the `crcmis-prod` task definition
   carrying `DYNA_REALTIME_SECRET` and `DYNA_REALTIME_URL` (the running service is not updated, so nothing restarts).
   Steps are idempotent and can be run one at a time with `--only <step>`.
2. **Deploy the code** the normal way (push to main), then run `bash wire-dyna-prod-env.sh --apply` to add the Dyna settings to the live service (the deploy builds from the RUNNING definition, so side revisions are dropped). Previously: it
   picks up the two Dyna settings and runs the new migrations.
3. Nothing to change on the ALB idle timeout: the gateway sends a WebSocket ping every 25 s, which keeps quiet
   connections open through the 60 s limit.
4. **Cloudflare** (owned by the OED account): confirm WebSockets are on for the zone, and add a WAF skip rule for
   `POST /api/internal/dyna/voice/ask` when the header `X-Dyna-Signature` is present, because the gateway calls Atlas through
   Cloudflare. Without this the WAF may block it.
5. **Smoke test on prod**: open Atlas as an account with voice turned on in Dyna Access, press the mic, say a question.
   Watch `/ecs/crcmis-dyna-realtime` and the Laravel log. Then test mic-denied, interrupting, and leaving the page.

Rollback: set the master "Voice by default" off and each person's voice to Off in Dyna Access (instant), or scale the ECS service to 0.
