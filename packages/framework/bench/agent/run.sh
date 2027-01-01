#!/bin/sh
# Fresh headless agents build each task in a new starter site; hidden tests judge the result.
# Usage: run.sh <empty output folder outside the repo> [task...]. Spends API credit (at most 1 USD a task).
# Needs claude (or its path in CLAUDE), php, node, and jsdom installed in packages/framework/tests/js.
# NOT A SANDBOX: the agent writes PHP that "mortise check" and "dev" run as you, with your
# environment and files. Run it in a container or a throwaway account if that matters.
set -e
here=$(cd "$(dirname "$0")" && pwd)
out=$1; shift
[ $# -gt 0 ] || set -- team contact filter blog search
mkdir -p "$out"; out=$(cd "$out" && pwd)
# Task folders are written over, so never inside the repository.
case "$out/" in "$(cd "$here/../../../.." && pwd)"/*) echo "Use a folder outside the repository" >&2; exit 2 ;; esac
for task in "$@"; do
    "$here/project.sh" "$out/$task" "$task"
    # Project settings only: nothing of the person running this reaches the agent.
    (cd "$out/$task" && timeout 900 "${CLAUDE:-claude}" -p "$(cat "$here/tasks/$task.txt")" --model "${MODEL:-sonnet}" \
        --setting-sources project --strict-mcp-config --no-session-persistence --max-budget-usd 1 \
        --tools Read,Write,Edit,Glob,Grep,Bash,Skill --permission-mode acceptEdits \
        --allowedTools "Bash(vendor/bin/mortise:*)" Skill \
        --output-format stream-json --verbose </dev/null >"$out/$task.jsonl" 2>"$out/$task.err") || true
    node "$here/summary.mjs" "$out/$task.jsonl" "$task" "$(node "$here/verify.mjs" "$out/$task" "$task")" | tee -a "$out/results.tsv"
done
