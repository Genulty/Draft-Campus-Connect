#!/usr/bin/env bash
# Own private MySQL + loopback application; nothing is loaded into shared data.
set -euo pipefail
cd "$(dirname "$0")/.."
port=${1:-3053}
if [[ ${2:-} != --local-demo ]] || ! [[ $port =~ ^[0-9]{4,5}$ ]] || (( 10#$port < 1024 || 10#$port > 65535 )); then
  printf 'Usage: bash tests/statdept-demo.sh [port] --local-demo\n' >&2
  exit 2
fi
port=$((10#$port))
if lsof -nP -iTCP:"$port" -sTCP:LISTEN >/dev/null 2>&1; then
  printf 'Port %s is occupied; choose another port. Existing demos will not be stopped.\n' "$port" >&2
  exit 2
fi
export CAMPUS_STAT_DEMO=1
bash tests/student-review-demo.sh "$port" &
launcher=$!
cleanup() { kill -TERM "$launcher" 2>/dev/null || true; wait "$launcher" 2>/dev/null || true; }
trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
record="../integration-$port.socket"
for ((i=0; i<240; i++)); do
  if [[ -f $record ]]; then break; fi
  kill -0 "$launcher" 2>/dev/null || exit 1
  sleep .25
done
[[ -f $record ]] || { printf 'Private database startup timed out.\n' >&2; exit 1; }
export DB_SOCKET
DB_SOCKET=$(cat "$record")
php -r '$s=getenv("DB_SOCKET"); if(!str_contains($s,"/campus-student-review-db."))exit(2); file_put_contents(dirname($s)."/statdept-owner.json",json_encode(["worktree"=>getcwd()]));'
php tests/fixtures/statdept-local.php --local-demo
printf 'Institutional analytics demo: http://localhost:%s/#stats\n' "$port"
printf 'Stat Department accounts (identical access): 400091, 400092; existing Aggregate: 400001.\n'
printf 'Use the project synthetic fixture password. Privacy policy is proposed; no official census or academic policy is approved.\n'
wait "$launcher"
