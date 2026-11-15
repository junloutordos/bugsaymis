#!/usr/bin/env bash
# Creates the AWS side of Dyna realtime voice. DRY RUN by default: it only prints what it would do.
#   bash apply.sh                 show the plan (nothing is changed)
#   bash apply.sh --apply         do everything below, in order, skipping what already exists
#   bash apply.sh --apply --only <step>[,<step>]   steps: ecr logs role secret sg tg rule image service laravel
#
# Not covered (done by hand, owned elsewhere): the Cloudflare WAF skip rule and WebSockets setting (OED account).
# NOTE: do NOT use the "laravel" step. The GitHub deploy builds from the task definition the service is RUNNING, not the latest
# revision, so a side revision is dropped. Use wire-dyna-prod-env.sh instead (it registers AND rolls the service).
set -euo pipefail

APPLY=0; ONLY=""
while [ $# -gt 0 ]; do case "$1" in --apply) APPLY=1;; --only) ONLY="$2"; shift;; *) echo "unknown option $1" >&2; exit 2;; esac; shift; done

HERE="$(cd "$(dirname "$0")" && pwd)"
REGION=ap-southeast-1; ACCOUNT=971422671747; CLUSTER=crcmis-prod
VPC=vpc-02b0c1b9e3a7dbbb0; SUBNETS="subnet-0f9acbbf28d4c8359 subnet-026e2663b590156a7"
ALB_ARN=arn:aws:elasticloadbalancing:ap-southeast-1:971422671747:loadbalancer/app/crcmis-alb/abc7fe31f3f2e539
LISTENER_443=arn:aws:elasticloadbalancing:ap-southeast-1:971422671747:listener/app/crcmis-alb/abc7fe31f3f2e539/3c1a35fad411c070
ALB_SG=sg-085e5ed01d0e3f6d4
REPO=crcmis/dyna-realtime; ECR=$ACCOUNT.dkr.ecr.$REGION.amazonaws.com
LOG_GROUP=/ecs/crcmis-dyna-realtime; ROLE=crcmis-dyna-realtime-task
SECRET_PARAM=/crcmis/prod/DYNA_REALTIME_SECRET; SG_NAME=crcmis-dyna-realtime-sg
TG_NAME=crcmis-dyna-realtime-tg; SERVICE=crcmis-dyna-realtime
PUBLIC_WS_URL="wss://mis.crc.pshs.edu.ph/dyna-ws"
export AWS_DEFAULT_REGION=$REGION AWS_PAGER=""

want() { [ -z "$ONLY" ] || [[ ",$ONLY," == *",$1,"* ]]; }
say()  { printf '\n==> %s\n' "$*"; }
act()  { if [ $APPLY -eq 1 ]; then echo "+ $*"; "$@"; else echo "[dry-run] $*"; fi; }

if want ecr; then say "1. ECR repository $REPO"
  if aws ecr describe-repositories --repository-names $REPO >/dev/null 2>&1; then echo "exists"; else
    act aws ecr create-repository --repository-name $REPO --image-scanning-configuration scanOnPush=true --image-tag-mutability MUTABLE; fi; fi

if want logs; then say "2. Log group $LOG_GROUP"
  if [ "$(aws logs describe-log-groups --log-group-name-prefix $LOG_GROUP --query 'length(logGroups[?logGroupName==`'$LOG_GROUP'`])' --output text)" != "0" ]; then echo "exists"; else
    act aws logs create-log-group --log-group-name $LOG_GROUP
    act aws logs put-retention-policy --log-group-name $LOG_GROUP --retention-in-days 30; fi; fi

if want role; then say "3. Task role $ROLE (Bedrock invoke on Nova 2 Sonic only)"
  if aws iam get-role --role-name $ROLE >/dev/null 2>&1; then echo "role exists (policy re-applied)"; else
    act aws iam create-role --role-name $ROLE --assume-role-policy-document '{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Principal":{"Service":"ecs-tasks.amazonaws.com"},"Action":"sts:AssumeRole"}]}'; fi
  act aws iam put-role-policy --role-name $ROLE --policy-name InvokeNova2SonicOnly --policy-document "file://$HERE/iam-policy.json"; fi

if want secret; then say "4. Shared secret $SECRET_PARAM (random; the value is never printed)"
  if aws ssm get-parameter --name $SECRET_PARAM >/dev/null 2>&1; then echo "exists"; else
    if [ $APPLY -eq 1 ]; then aws ssm put-parameter --name $SECRET_PARAM --type SecureString --value "$(openssl rand -hex 32)" --description "Dyna realtime voice: shared HMAC secret between Laravel and the gateway" >/dev/null && echo "+ created"; else echo "[dry-run] aws ssm put-parameter --name $SECRET_PARAM --type SecureString --value <random 64 hex>"; fi; fi; fi

if want sg; then say "5. Security group $SG_NAME (inbound 8090 from the load balancer only)"
  SG_ID=$(aws ec2 describe-security-groups --filters Name=group-name,Values=$SG_NAME Name=vpc-id,Values=$VPC --query 'SecurityGroups[0].GroupId' --output text)
  if [ "$SG_ID" != "None" ]; then echo "exists: $SG_ID"; else
    if [ $APPLY -eq 1 ]; then SG_ID=$(aws ec2 create-security-group --group-name $SG_NAME --description "Dyna realtime voice gateway" --vpc-id $VPC --query GroupId --output text); echo "+ created $SG_ID"
      aws ec2 authorize-security-group-ingress --group-id $SG_ID --protocol tcp --port 8090 --source-group $ALB_SG >/dev/null && echo "+ allowed 8090 from $ALB_SG"
    else echo "[dry-run] aws ec2 create-security-group $SG_NAME in $VPC; authorize-security-group-ingress tcp 8090 from $ALB_SG"; fi; fi; fi

if want tg; then say "6. Target group $TG_NAME and listener rule /dyna-ws*"
  TG_ARN=$(aws elbv2 describe-target-groups --names $TG_NAME --query 'TargetGroups[0].TargetGroupArn' --output text 2>/dev/null || true)
  if [ -n "$TG_ARN" ] && [ "$TG_ARN" != "None" ]; then echo "target group exists"; else
    if [ $APPLY -eq 1 ]; then TG_ARN=$(aws elbv2 create-target-group --name $TG_NAME --protocol HTTP --port 8090 --vpc-id $VPC --target-type ip --health-check-path /health --health-check-interval-seconds 30 --healthy-threshold-count 2 --query 'TargetGroups[0].TargetGroupArn' --output text); echo "+ created $TG_ARN"
    else echo "[dry-run] aws elbv2 create-target-group $TG_NAME (HTTP 8090, ip, health /health)"; fi; fi; fi

if want rule; then say "7. Listener rule: path /dyna-ws* on the 443 listener"
  TG_ARN=$(aws elbv2 describe-target-groups --names $TG_NAME --query 'TargetGroups[0].TargetGroupArn' --output text 2>/dev/null || echo none)
  EXISTING=$(aws elbv2 describe-rules --listener-arn $LISTENER_443 --query 'Rules[?Conditions[?Field==`path-pattern` && contains(Values[0], `dyna-ws`)]] | length(@)' --output text)
  if [ "$EXISTING" != "0" ]; then echo "rule exists"; else
    PRIORITY=$(aws elbv2 describe-rules --listener-arn $LISTENER_443 --query 'max([Rules[?Priority!=`default`].Priority | [] | map(&to_number(@), @)[]] || [`0`])' --output text 2>/dev/null || echo 0); PRIORITY=$(( ${PRIORITY/None/0} + 10 ))
    act aws elbv2 create-rule --listener-arn $LISTENER_443 --priority $PRIORITY --conditions Field=path-pattern,Values='/dyna-ws*' --actions Type=forward,TargetGroupArn=${TG_ARN}; fi; fi

if want image; then say "8. Build and push the gateway image"
  TAG=$(git -C "$HERE" rev-parse --short HEAD)
  act bash -c "aws ecr get-login-password | docker login --username AWS --password-stdin $ECR"
  act docker build --platform linux/amd64 -t $ECR/$REPO:$TAG -t $ECR/$REPO:latest "$HERE/.."
  act docker push $ECR/$REPO:$TAG
  act docker push $ECR/$REPO:latest; fi

if want service; then say "9. ECS service $SERVICE (Fargate, 1 task, private subnets)"
  TAG=$(git -C "$HERE" rev-parse --short HEAD)
  SG_ID=$(aws ec2 describe-security-groups --filters Name=group-name,Values=$SG_NAME Name=vpc-id,Values=$VPC --query 'SecurityGroups[0].GroupId' --output text)
  TG_ARN=$(aws elbv2 describe-target-groups --names $TG_NAME --query 'TargetGroups[0].TargetGroupArn' --output text 2>/dev/null || echo none)
  TD=$(mktemp); sed "s#REPLACE_WITH_TAG#$TAG#" "$HERE/task-definition.json" > $TD
  if aws ecs describe-services --cluster $CLUSTER --services $SERVICE --query 'services[?status==`ACTIVE`] | length(@)' --output text | grep -qv '^0$'; then echo "service exists"; else
    act aws ecs register-task-definition --cli-input-json "file://$TD" --query taskDefinition.taskDefinitionArn
    act aws ecs create-service --cluster $CLUSTER --service-name $SERVICE --task-definition crcmis-dyna-realtime --desired-count 1 --launch-type FARGATE \
      --network-configuration "awsvpcConfiguration={subnets=[${SUBNETS// /,}],securityGroups=[$SG_ID],assignPublicIp=DISABLED}" \
      --load-balancers "targetGroupArn=$TG_ARN,containerName=dyna-realtime,containerPort=8090" --health-check-grace-period-seconds 30; fi; fi

if want laravel; then echo "step 10 is superseded by wire-dyna-prod-env.sh (see the note at the top)"; else :; fi
if false; then say "10. crcmis-prod: register a new task definition revision with DYNA_REALTIME_SECRET and DYNA_REALTIME_URL (service NOT updated)"
  if [ $APPLY -eq 1 ]; then
    NEW=$(aws ecs describe-task-definition --task-definition crcmis-prod --query taskDefinition --output json | jq --arg url "$PUBLIC_WS_URL" --arg secretArn "arn:aws:ssm:$REGION:$ACCOUNT:parameter$SECRET_PARAM" '
      del(.taskDefinitionArn,.revision,.status,.requiresAttributes,.compatibilities,.registeredAt,.registeredBy)
      | .containerDefinitions |= map(if .name == "nginx" then
          .secrets = ((.secrets // []) | map(select(.name != "DYNA_REALTIME_SECRET")) + [{name:"DYNA_REALTIME_SECRET", valueFrom:$secretArn}])
          | .environment = ((.environment // []) | map(select(.name != "DYNA_REALTIME_URL")) + [{name:"DYNA_REALTIME_URL", value:$url}])
        else . end)')
    echo "$NEW" > /tmp/crcmis-prod-td.json
    echo "+ aws ecs register-task-definition (crcmis-prod + 2 Dyna settings, container nginx)"
    aws ecs register-task-definition --cli-input-json file:///tmp/crcmis-prod-td.json --query 'taskDefinition.[family,revision]' --output text
  else echo "[dry-run] describe crcmis-prod, add secret DYNA_REALTIME_SECRET ($SECRET_PARAM) and env DYNA_REALTIME_URL=$PUBLIC_WS_URL to container nginx, register a new revision (no service update)"; fi; fi

say "Done$([ $APPLY -eq 1 ] || echo ' (dry run: nothing changed)')"
