#!/usr/bin/env bash
# Adds the Dyna settings to the crcmis-prod web service. DRY RUN by default.
#   bash wire-dyna-prod-env.sh [--model us.openai.gpt-6-sol]          show the change
#   bash wire-dyna-prod-env.sh --apply [--model ...]                  register the revision AND roll the web service to it
#
# Why this exists: the GitHub deploy builds each release from the task definition the SERVICE IS RUNNING (not the latest
# revision), so settings registered on a side revision are dropped by the next deploy. This starts from the running definition
# and rolls the service onto the result, so the settings stick across deploys.
# Adds to the nginx container (which runs Laravel): env BEDROCK_DYNA_MODEL_ID, env DYNA_REALTIME_URL, secret DYNA_REALTIME_SECRET.
set -euo pipefail
APPLY=0; MODEL="us.openai.gpt-6-sol"
while [ $# -gt 0 ]; do case "$1" in --apply) APPLY=1;; --model) MODEL="$2"; shift;; *) echo "unknown option $1" >&2; exit 2;; esac; shift; done
REGION=ap-southeast-1; ACCOUNT=971422671747; CLUSTER=crcmis-prod; SERVICE=crcmis-prod-service
SECRET_ARN="arn:aws:ssm:$REGION:$ACCOUNT:parameter/crcmis/prod/DYNA_REALTIME_SECRET"; WS_URL="wss://mis.crc.pshs.edu.ph/dyna-ws"
export AWS_DEFAULT_REGION=$REGION AWS_PAGER=""

CURRENT=$(aws ecs describe-services --cluster $CLUSTER --services $SERVICE --query 'services[0].taskDefinition' --output text)
echo "Service is running: ${CURRENT##*/}"
NEW=$(aws ecs describe-task-definition --task-definition "$CURRENT" --query taskDefinition --output json | jq --arg m "$MODEL" --arg url "$WS_URL" --arg secretArn "$SECRET_ARN" '
  del(.taskDefinitionArn,.revision,.status,.requiresAttributes,.compatibilities,.registeredAt,.registeredBy)
  | .containerDefinitions |= map(if .name == "nginx" then
      .environment = ((.environment // []) | map(select(.name != "BEDROCK_DYNA_MODEL_ID" and .name != "DYNA_REALTIME_URL"))
        + [{name:"BEDROCK_DYNA_MODEL_ID", value:$m}, {name:"DYNA_REALTIME_URL", value:$url}])
      | .secrets = ((.secrets // []) | map(select(.name != "DYNA_REALTIME_SECRET")) + [{name:"DYNA_REALTIME_SECRET", valueFrom:$secretArn}])
    else . end)')
echo "Adds to nginx: BEDROCK_DYNA_MODEL_ID=$MODEL, DYNA_REALTIME_URL=$WS_URL, secret DYNA_REALTIME_SECRET"
if [ $APPLY -eq 1 ]; then
  echo "$NEW" > /tmp/crcmis-prod-td-wire.json
  ARN=$(aws ecs register-task-definition --cli-input-json file:///tmp/crcmis-prod-td-wire.json --query taskDefinition.taskDefinitionArn --output text)
  echo "+ registered ${ARN##*/}"
  aws ecs update-service --cluster $CLUSTER --service $SERVICE --task-definition "$ARN" --query 'service.[serviceName,deployments[0].rolloutState]' --output text
  echo "+ rolling the web service (blue/green); poll: aws ecs describe-services --cluster $CLUSTER --services $SERVICE"
else
  echo "[dry-run] would register a new revision from the running definition and update $SERVICE to it"
fi
