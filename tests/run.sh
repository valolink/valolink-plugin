#!/usr/bin/env bash
#
# Run the tests that need nothing but PHP and Node; with WP_LOAD set, also the
# ones that take a WordPress that way.
#
# Usage:
#   tests/run.sh
#   WP_LOAD=~/valolink/localwp/wp/wp-load.php tests/run.sh
#
# Left out, and listed at the end: tests run through `wp eval-file` on a site
# with the plugin installed, and editor-validate.cjs (needs Playwright and a
# compiled file). release.sh runs this before it tags.

set -uo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")/.."

failed=()
skipped=()
ran=0

# Exit 2 is the tests' "cannot run on this install" (no Fusion Builder, no MySQL).
run() {
    local out rc
    out="$("$@" 2>&1)"
    rc=$?
    if [ $rc -eq 0 ]; then
        ran=$((ran + 1))
        echo "ok    ${*: -1}"
    elif [ $rc -eq 2 ]; then
        skipped+=("${*: -1} ($(echo "$out" | grep -v '^Warning: Module' | grep . | tail -1))")
    else
        ran=$((ran + 1))
        echo "FAIL  ${*: -1}"
        echo "$out" | grep -E '^(FAIL|Fatal|PHP Fatal|Error)' | head -20 | sed 's/^/      /'
        failed+=("${*: -1}")
    fi
}

for t in tests/*.php; do
    case "$t" in
        *-wp.php)
            if ! grep -q "getenv('WP_LOAD')" "$t"; then
                skipped+=("$t (wp eval-file)")
            elif [ -n "${WP_LOAD:-}" ]; then
                run php "$t"
            else
                skipped+=("$t (set WP_LOAD)")
            fi
            ;;
        *) run php "$t" ;;
    esac
done

for t in tests/*.cjs; do
    case "$t" in
        tests/editor-validate.cjs) skipped+=("$t (Playwright)") ;;
        *)
            if command -v node >/dev/null 2>&1; then run node "$t"; else skipped+=("$t (no node)"); fi
            ;;
    esac
done

echo
echo "$ran run, ${#failed[@]} failed, ${#skipped[@]} skipped"
for s in "${skipped[@]}"; do echo "  skipped: $s"; done
[ ${#failed[@]} -eq 0 ]
