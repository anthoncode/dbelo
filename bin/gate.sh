#!/usr/bin/env bash
#
# Run the real gate and leave the WHOLE output somewhere it can be read.
#
# ── WHY THIS EXISTS ──────────────────────────────────────────────────────
#
# Every check in this project has been read over somebody's shoulder, pasted
# into a chat by hand and trimmed with `tail` to fit. That trimming is not
# free: three separate times today the one line that explained a failure was
# the line that got cut — a truncated exception, a status code, the name of
# the test that actually broke — and each one cost a round trip to ask for
# it again.
#
# A file has no tail. Run this, and the complete output is on disk.
#
# ── WHAT IT RUNS ─────────────────────────────────────────────────────────
#
#   bash bin/gate.sh            the real CI gate: pint, phpstan, tests
#   bash bin/gate.sh Landing    just the tests matching that filter
#
# The no-argument form is deliberately the same thing GitHub Actions runs
# (`composer ci:check`). A gate that differs from CI is how you ship a
# change that passes locally and fails in the pipeline -- and worse, how you
# come to trust a result that was never the real one.
#
# ── IT WRITES THE LOG *AND* RETURNS THE VERDICT ──────────────────────────
#
# Two properties, and the first version of this file confused them.
#
# It must ALWAYS produce a readable artefact — a script that dies before
# writing its log is the problem it was written to solve. So nothing is
# allowed to abort it: no `set -e`, and the whole run is captured.
#
# But it must ALSO return the verdict, and the first version did not. It
# recorded the exit code inside the file and then handed the shell a
# cheerful zero. Which meant this, pasted a dozen times and believed every
# time, was never a guard at all:
#
#     bash bin/gate.sh && bash bin/ship.sh "..."
#
# The && always held. Two broken commits went to main behind a gate that had
# already noticed and could not say so out loud.
#
# Writing the log and returning the code are not in tension: write first,
# then exit with it. That is what the last line does, and it is the whole
# reason this script is worth running.

set -u

cd "$(dirname "$0")/.." || exit 1

OUT="storage/logs/gate.txt"
mkdir -p "$(dirname "$OUT")"

{
    echo "=== $(date '+%Y-%m-%d %H:%M:%S') ==="
    echo "=== git: $(git rev-parse --short HEAD 2>/dev/null || echo '?') $(git status --porcelain 2>/dev/null | wc -l | tr -d ' ') uncommitted ==="
    echo

    if [ "$#" -gt 0 ]; then
        echo "=== php artisan test --filter=$1 ==="
        php artisan test --filter="$1"
    else
        echo "=== composer ci:check ==="
        composer ci:check
    fi

    # Captured into a variable on the line after the command, because `$?`
    # read any later than that returns the status of whatever ran in
    # between -- an echo, in the first version of this file, which reported
    # a cheerful "exit: 0" over a failing gate. A status line that is
    # always zero is worse than no status line: it is a check that lies.
    code=$?

    echo
    echo "=== exit: $code ==="
} > "$OUT" 2>&1

# Only the verdict on screen. The detail is in the file, in full.
tail -4 "$OUT"
echo

if [ "${code:-1}" -eq 0 ]; then
    echo "--> GATE PASSED. Full output: $OUT"
else
    echo "--> GATE FAILED (exit ${code:-1}). Full output: $OUT"
fi

# The log is written and shown; only now is it safe to carry the verdict out
# to the shell. Anything chained behind `&&` depends on this line existing.
exit "${code:-1}"
