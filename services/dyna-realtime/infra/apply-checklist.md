# Dyna realtime voice: what to create in AWS and Cloudflare

Nothing here has been applied. Do it in this order, and stop after the prototype gate (step 0) if Nova does not handle
Filipino speech well enough.

0. **Prototype gate (before creating anything).** In the Bedrock console (ap-northeast-1 Tokyo, the closest Nova 2 Sonic
   region to the campus; Singapore does not have it) enable model access for Amazon Nova 2 Sonic
   (`amazon.nova-2-sonic-v1:0`). Confirm the exact foundation-model or inference-profile ARN and fix `iam-policy.json` to match.
   Test 10 real staff phrases, including Taglish and Filipino names and places. Go / no-go.
1. **SSM**: create SecureString `/crcmis/prod/DYNA_REALTIME_SECRET` (a long random value). Set the same value as
   `DYNA_REALTIME_SECRET` for the Laravel container (an SSM parameter injected like the others), and set
   `DYNA_REALTIME_URL=wss://mis.crc.pshs.edu.ph/dyna-ws` there too.
2. **ECR**: create repo `crcmis/dyna-realtime`. Then run the "Dyna realtime image" GitHub workflow by hand (workflow_dispatch).
3. **IAM**: create roles `crcmis-dyna-realtime-task` (attach `iam-policy.json`) and `crcmis-dyna-realtime-execution`
   (AmazonECSTaskExecutionRolePolicy plus read on the SSM parameter above).
4. **CloudWatch**: log group `/ecs/crcmis-dyna-realtime`.
5. **ECS**: register `task-definition.json` (fill the image tag), create service `crcmis-dyna-realtime` (Fargate, desired 1,
   private subnets with NAT egress, a security group that allows inbound 8090 from the ALB only).
6. **ALB** (`crcmis-alb`): target group (HTTP 8090, health check `/health`, stickiness off) and a listener rule on the HTTPS
   listener: path `/dyna-ws*` forwards to it unchanged (the gateway serves `/dyna-ws`). Raise the ALB idle timeout to
   3600 s so long WebSocket sessions are not cut.
7. **Cloudflare** (owned by the OED account): confirm WebSockets are on for the zone, and add a WAF skip rule for
   `POST /api/internal/dyna/voice/ask` when the header `X-Dyna-Signature` is present, because the gateway calls Atlas through
   Cloudflare. Without this the WAF may block it.
8. **Smoke test on prod**: open Atlas as an account with voice turned on in Dyna Access, press the mic, say a question.
   Watch `/ecs/crcmis-dyna-realtime` and the Laravel log. Then test mic-denied, interrupting, and leaving the page.

Rollback: set the master "Voice by default" off and each person's voice to Off in Dyna Access (instant), or scale the ECS service to 0.
