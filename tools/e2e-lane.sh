#!/usr/bin/env bash
# SPDX-License-Identifier: AGPL-3.0-or-later
#
# The end-to-end suite with every companion plugin, on a build runner lane, never on the desktop:
#
#   systemd-run --user --scope -p MemoryMax=<cap> -p MemorySwapMax=0 taskset -c <cores> bash tools/e2e-lane.sh
#
# It reads this repo and the companions' repos next to it, read-only and at the commits that are checked out (Git and
# Commits: no exports). The Composer packages and the containers live in memory and are removed at the end.
# The containers use the host's network, on 127.0.0.1 only: ports 3306, 8080 and, for a scheduled import, 8081 must be free.
# E2E_SOURCES limits the run to some sources, E2E_COMPANIONS=0 leaves the companions out.
set -uo pipefail
COMPOSER_IMAGE="docker.io/library/composer@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e" # 2
repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
store="/dev/shm/wp-e2e-$$"
if [ -n "$(git -C "$repo" --no-optional-locks status --porcelain)" ]; then
    echo "e2e: FAIL, $repo has uncommitted changes; it tests one commit" >&2
    exit 1
fi
if [ -n "$(ss -Hltn '( sport = :3306 or sport = :8080 or sport = :8081 )')" ]; then
    echo "e2e: FAIL, port 3306, 8080 or 8081 is in use" >&2
    exit 1
fi
mkdir -m 700 "$store" && mkdir "$store/vendor" "$store/tmp" "$store/podman" && mkdir -p "$repo/vendor" || exit 1
trap 'command podman unshare rm -rf "$store"' EXIT
trap 'exit 143' TERM INT

podman --root "$store/podman/root" --runroot "$store/podman/run" run --cgroups=disabled --network host --rm \
    -v "$repo:/app:ro" -v "$store/vendor:/app/vendor" -w /app -e COMPOSER_IPRESOLVE=4 "$COMPOSER_IMAGE" \
    composer install --no-interaction --no-progress --no-scripts --ignore-platform-reqs || exit 1
TMPDIR="$store/tmp" E2E_NETWORK=host E2E_PODMAN_ROOT="$store/podman" E2E_VENDOR="$store/vendor" E2E_COMPANIONS="${E2E_COMPANIONS:-1}" \
    E2E_COMPANIONS_FROM="$(dirname "$repo")" bash "$repo/tests/e2e/run.sh"
status=$?
echo "e2e: $([ "$status" = 0 ] && echo PASS || echo FAIL) at $(git -C "$repo" rev-parse --short HEAD), companions ${E2E_COMPANIONS:-1}, sources ${E2E_SOURCES:-all}"
exit "$status"
