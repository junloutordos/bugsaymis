#!/usr/bin/env bash
# Points Dyna (only Dyna) at a different Bedrock model in production. DRY RUN by default.
#   bash switch-dyna-model.sh                       show what would change
#   bash switch-dyna-model.sh --apply               do it
#   bash switch-dyna-model.sh --apply --model us.openai.gpt-6-sol
#
# 1. IAM: the app's task role (crcmisECSTaskRole, policy DynaBedrockAccess) allows foundation models in us-east-1 only, but the
#    "us." inference profile of an OpenAI model can route to us-east-2 and us-west-2 as well, where calls would be denied at random.
#    This adds exactly those two foundation-model ARNs for the chosen model. Nothing is removed.
# 2. Task definition: use wire-dyna-prod-env.sh for this part (it starts from the running definition and rolls the service). A side
#    revision registered here is dropped by the next GitHub deploy, which builds from the definition the service is running.
# Meeting minutes, error/software-request triage and teacher remarks keep using BEDROCK_INFERENCE_PROFILE_ID (Nova Pro).
set -euo pipefail
APPLY=0; MODEL="us.openai.gpt-6-sol"
while [ $# -gt 0 ]; do case "$1" in --apply) APPLY=1;; --model) MODEL="$2"; shift;; *) echo "unknown option $1" >&2; exit 2;; esac; shift; done
ROLE=crcmisECSTaskRole; POLICY=DynaBedrockAccess; FAMILY=crcmis-prod; REGION=ap-southeast-1
BASE_MODEL="${MODEL#*.}"            # us.openai.gpt-6-sol -> openai.gpt-6-sol
export AWS_DEFAULT_REGION=$REGION AWS_PAGER=""

echo "Model for Dyna: $MODEL   (foundation model: $BASE_MODEL)"
BEFORE=$(mktemp); AFTER=$(mktemp)
aws iam get-role-policy --role-name $ROLE --policy-name $POLICY --query PolicyDocument --output json > "$BEFORE"
python3 - "$BEFORE" "$AFTER" "$BASE_MODEL" <<'PY'
import json, sys
before, after, base = sys.argv[1:4]
d = json.load(open(before))
st = [s for s in d['Statement'] if s.get('Sid') == 'DynaBedrockInvoke'][0]
extra = [f'arn:aws:bedrock:{r}::foundation-model/{base}' for r in ('us-east-2', 'us-west-2')]
st['Resource'] = list(dict.fromkeys(st['Resource'] + extra))
json.dump(d, open(after, 'w'), indent=2)
print('IAM resources after:', json.dumps(st['Resource']))
PY
echo; echo "IAM policy change (diff):"; diff <(python3 -m json.tool "$BEFORE") <(python3 -m json.tool "$AFTER") || true

if [ $APPLY -eq 1 ]; then
  aws iam put-role-policy --role-name $ROLE --policy-name $POLICY --policy-document "file://$AFTER" && echo "+ IAM policy updated"
  NEW=$(aws ecs describe-task-definition --task-definition $FAMILY --query taskDefinition --output json | jq --arg m "$MODEL" '
    del(.taskDefinitionArn,.revision,.status,.requiresAttributes,.compatibilities,.registeredAt,.registeredBy)
    | .containerDefinitions |= map(if .name == "nginx" then .environment = ((.environment // []) | map(select(.name != "BEDROCK_DYNA_MODEL_ID")) + [{name:"BEDROCK_DYNA_MODEL_ID", value:$m}]) else . end)')
  echo "$NEW" > /tmp/crcmis-prod-td-model.json
  aws ecs register-task-definition --cli-input-json file:///tmp/crcmis-prod-td-model.json --query 'taskDefinition.[family,revision]' --output text
else
  echo; echo "[dry-run] would put-role-policy $POLICY on $ROLE, then register a new $FAMILY revision with BEDROCK_DYNA_MODEL_ID=$MODEL (service not updated)"
fi
