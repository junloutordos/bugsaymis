#!/usr/bin/env bash
# Waits for the web service's NEW blue/green deployment to finish, and fails if it rolled back.
# PREV_DEPLOYMENT is the newest service deployment from before update-service. Without it, the
# "latest" one can still be the previous rollout for a few seconds, which already says SUCCESSFUL.
set -uo pipefail

CLUSTER=crcmis-prod
SERVICE=crcmis-prod-service
PAUSE="${PAUSE:-10}"

SD=""
for i in $(seq 1 30); do
  latest=$(aws ecs list-service-deployments --cluster "$CLUSTER" --service "$SERVICE" \
    --query 'sort_by(serviceDeployments, &createdAt)[-1].serviceDeploymentArn' --output text 2>/dev/null)
  if [ -n "$latest" ] && [ "$latest" != "None" ] && [ "$latest" != "${PREV_DEPLOYMENT:-}" ]; then
    SD="$latest"
    break
  fi
  echo "Waiting for the new service deployment to appear... ($i)"
  sleep "$PAUSE"
done
if [ -z "$SD" ]; then
  echo "::error::No new service deployment appeared. Check the service in ECS before relying on this release."
  exit 1
fi
echo "Tracking service deployment: $SD"

# Poll to terminal. Long enough for scale-up, traffic shift, bake and clean-up.
STATUS=""
for i in $(seq 1 60); do
  STATUS=$(aws ecs describe-service-deployments --service-deployment-arns "$SD" \
    --query 'serviceDeployments[0].status' --output text)
  STAGE=$(aws ecs describe-service-deployments --service-deployment-arns "$SD" \
    --query 'serviceDeployments[0].lifecycleStage' --output text)
  echo "[$i/60] status=$STATUS stage=$STAGE"
  case "$STATUS" in
    SUCCESSFUL)
      echo "Blue/green deployment succeeded." && exit 0 ;;
    ROLLBACK_SUCCESSFUL|ROLLBACK_FAILED|ROLLBACK_IN_PROGRESS|STOPPED|STOP_REQUESTED)
      echo "::error::Deployment did not succeed (status=$STATUS). Rolled back — live traffic remains on the previous (blue) version."
      exit 1 ;;
  esac
  sleep $((PAUSE * 3))
done
echo "::error::Timed out waiting for deployment to reach a terminal state (last status=$STATUS)."
exit 1
