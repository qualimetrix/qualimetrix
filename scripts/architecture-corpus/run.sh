#!/usr/bin/env bash
# Manual macOS corpus capture. Keep all identifiers and raw reports local.
set -euo pipefail
umask 077
exec 2>/dev/null
trap 'echo "Corpus capture failed at line $LINENO."' ERR
root=$(cd "$(dirname "$0")/../.." && pwd -P)
[[ $# == 2 && -f $2 ]] || { echo "Usage: bash run.sh ID CONFIG"; exit 2; }
# A hook can select another repository even when git receives -C.
local_vars=$(git rev-parse --local-env-vars)
while IFS= read -r name; do
    [[ $name == GIT_* ]]
    unset "$name"
done <<< "$local_vars"
export GIT_NO_REPLACE_OBJECTS=1
source_dir=$(jq -er --arg id "$1" '
    [.projects[] | select(.id == $id)] | select(length == 1) | .[0].path
    | select(type == "string" and startswith("/"))
' "$root/benchmarks/local-projects.json")
revision=$(git -C "$source_dir" rev-parse --verify --end-of-options "${QMX_CORPUS_REVISION:-HEAD}^{commit}")
repo=$(git -C "$source_dir" rev-parse --show-toplevel)
prefix=$(git -C "$source_dir" rev-parse --show-prefix)
[[ "$source_dir" -ef "$repo/$prefix" ]]
config=$(cd "$(dirname "$2")" && pwd -P)/$(basename "$2")
scratch=$(mktemp -d)
scratch=$(cd "$scratch" && pwd -P)
trap 'rm -rf -- "$scratch"' EXIT
mkdir "$scratch/project"
git -C "$repo" archive "$revision" | tar -xf - -C "$scratch/project"
mkdir -p "$root/benchmark-results/architecture"
out=$(mktemp -d "$root/benchmark-results/architecture/run.XXXXXXXX")
cd "$scratch/project"
[[ -d ./$prefix ]]
scope="./$prefix"
if [[ $prefix == */src/ && -f ./${prefix%src/}composer.json ]]; then
    cd "./${prefix%src/}"
    scope=./src/
fi
product=$(git -C "$root" rev-parse HEAD)
lock=$(shasum -a 256 "$root/composer.lock" | cut -d' ' -f1)
configHash=$(shasum -a 256 "$config" | cut -d' ' -f1)
runtime=$(php -r 'echo PHP_VERSION;')
for action in snapshot:export check; do
    options=(--config="$config" --format=json --workers=0 --no-cache --cache-dir="$scratch/cache")
    if [[ $action == check ]]; then
        options+=("$scope" '--only-rule=architecture.*' --format-opt=limit=0)
    else
        options+=(--path="$scope")
    fi
    status=0
    LC_ALL=C /usr/bin/time -lp php -d memory_limit=-1 "$root/bin/qmx" "$action" \
        "${options[@]}" > "$out/$action.json" 2> "$scratch/time" || status=$?
    wall=$(awk '$1 == "real" {print $2}' "$scratch/time")
    rss=$(awk '/maximum resident set size/ {print $1}' "$scratch/time")
    jq -en --arg id "$1" --arg revision "$revision" --arg prefix "$prefix" \
        --arg product "$product" --arg action "$action" --arg lock "$lock" \
        --arg configHash "$configHash" --arg runtime "$runtime" \
        --argjson exit "$status" --argjson seconds "$wall" --argjson rssBytes "$rss" \
        '{$id,$revision,$prefix,$product,$action,$exit,$seconds,$rssBytes,$lock,$configHash,$runtime}' \
        > "$out/$action.stats.json"
    if [[ $action == check ]]; then
        (( status <= 2 ))
        jq -e 'select(.coverage.complete == true and (.coverage.analyzed | type == "number" and . > 0))
            | select(.violationsMeta.truncated == false)
            | .violations | select(type == "array") | group_by(.channel)
            | map({key: .[0].channel, value: length}) | from_entries' \
            "$out/$action.json" > "$out/channels.json"
    else
        (( status == 0 ))
        jq -e '.complete == true and (.nodes | type == "array") and (.edges | type == "array")' "$out/$action.json" >/dev/null
    fi
done
echo "Captured ${out##*/}."
