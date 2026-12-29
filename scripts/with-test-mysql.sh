#!/usr/bin/env bash
# Run a command against a private MySQL server: never a developer's Craft database.
set -euo pipefail
work=$(mktemp -d /tmp/bunny-stream-mysql.XXXXXXXX)
server=''
cleanup() {
    if [[ -n "$server" ]]; then
        kill "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    rm -rf "$work"
}
trap cleanup EXIT
socket="$work/mysql.sock"
args=(--no-defaults --datadir="$work/data" --log-error="$work/mysql.log" --secure-file-priv=NULL)
mysqld "${args[@]}" --initialize-insecure || { cat "$work/mysql.log" >&2; exit 1; }
mysqld "${args[@]}" --skip-networking --mysqlx=OFF --socket="$socket" --pid-file="$work/mysql.pid" &
server=$!
for ((i=0; i<120; i++)); do
    [[ -S "$socket" ]] && break
    if ! kill -0 "$server" 2>/dev/null; then cat "$work/mysql.log" >&2; exit 1; fi
    sleep 0.25
done
mysql --no-defaults --user=root --socket="$socket" --execute='CREATE DATABASE stream_test'
export TEST_DB_DSN="mysql:unix_socket=$socket;dbname=stream_test" TEST_DB_USER=root TEST_DB_PASSWORD=
"$@"
