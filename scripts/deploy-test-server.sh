#!/usr/bin/env bash
#
# Sends `scripts/deploy-release.sh` to the test server and runs it there (#2171). Called by
# `.github/workflows/deploy-test-server.yml`, which takes every value below from the
# `test-server` environment's secrets, except the tag.
#
#   DEPLOY_TAG          the release tag to deploy
#   DEPLOY_HOST         the server's name or address
#   DEPLOY_KNOWN_HOSTS  its line or lines for an SSH `known_hosts` file
#   DEPLOY_USER         the account that owns the application
#   DEPLOY_PATH         the application's directory, as an absolute path
#   DEPLOY_SSH_KEY      the private key that account accepts
#
# THE OUTPUT IS PUBLIC. `ssh` names the host, its address and the account in its messages, so they
# are not printed: a known one is reported in fixed words instead.

set -euo pipefail

missing=0
for name in DEPLOY_HOST DEPLOY_KNOWN_HOSTS DEPLOY_USER DEPLOY_PATH DEPLOY_SSH_KEY; do
    if [ -z "${!name:-}" ]; then
        echo "::error::The test-server environment has no $name secret."
        missing=1
    fi
done

if [ "$missing" -ne 0 ]; then
    exit 1
fi

if ! [[ "${DEPLOY_TAG:-}" =~ ^v[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.-]+)?$ ]]; then
    echo '::error::The tag is not a release tag such as v1.2.3.'
    exit 1
fi

umask 077
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
printf '%s\n' "$DEPLOY_SSH_KEY" > "$work/key"
printf '%s\n' "$DEPLOY_KNOWN_HOSTS" > "$work/known_hosts"

status=0
ssh -T \
    -i "$work/key" \
    -o IdentitiesOnly=yes \
    -o BatchMode=yes \
    -o StrictHostKeyChecking=yes \
    -o UserKnownHostsFile="$work/known_hosts" \
    -o ConnectTimeout=30 \
    -o ServerAliveInterval=30 \
    -o ServerAliveCountMax=10 \
    -l "$DEPLOY_USER" \
    -- "$DEPLOY_HOST" \
    "bash -s -- $(printf '%q %q' "$DEPLOY_TAG" "$DEPLOY_PATH")" \
    < "$(dirname "$0")/deploy-release.sh" \
    2> "$work/stderr" || status=$?

if [ "$status" -eq 0 ]; then
    exit 0
fi

# `deploy-release.sh` never exits 255, so this is the connection
if [ "$status" -eq 255 ]; then
    reason='The connection failed or was cut off.'
    if grep -qi 'host key verification failed' "$work/stderr"; then
        reason="The server's host key does not match DEPLOY_KNOWN_HOSTS."
    elif grep -qi 'permission denied' "$work/stderr"; then
        reason='The server refused DEPLOY_SSH_KEY for DEPLOY_USER.'
    elif grep -qiE 'could not resolve|timed out|connection refused|no route to host' "$work/stderr"; then
        reason='The server at DEPLOY_HOST did not answer.'
    fi
    echo "::error::$reason"
else
    echo '::error::The deploy failed. The last lines above name the step, and the commit to roll back to if anything was changed.'
fi

exit 1
