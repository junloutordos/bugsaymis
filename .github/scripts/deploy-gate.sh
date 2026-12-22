#!/usr/bin/env bash
# Decides whether a deploy still has to run the tests. Writes mode=... to $GITHUB_OUTPUT:
#   skip   - someone asked to skip (hotfix): "[skip tests]" in the head commit, or the manual input
#   passed - CI already passed on exactly these files (same git tree), e.g. a clean merge of a tested branch
#   test   - everything else, including when the lookup itself fails
set -euo pipefail

if [[ "${SKIP_TESTS:-}" == "true" || "${COMMIT_MESSAGE:-}" == *"[skip tests]"* ]]; then
  mode=skip
  echo "::warning::Tests skipped on request. This deploy is NOT gated."
else
  tree=$(git rev-parse 'HEAD^{tree}')
  # Only push/manual runs: a pull_request run tests a merge commit, not the files of its head commit.
  run=$(gh api "repos/${GITHUB_REPOSITORY}/actions/workflows/ci.yml/runs?status=success&per_page=100" \
    --jq "[.workflow_runs[] | select(.head_commit.tree_id == \"${tree}\" and (.event == \"push\" or .event == \"workflow_dispatch\"))][0].html_url // empty") || run=""
  if [[ -n "$run" ]]; then
    mode=passed
    echo "CI already passed on these files: $run"
  else
    mode=test
    echo "No passing CI run for tree $tree; running the tests before the rollout."
  fi
fi

echo "mode=$mode" >> "${GITHUB_OUTPUT:-/dev/stdout}"
