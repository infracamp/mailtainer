#!/bin/bash

set -Ee -o pipefail

log() {
    local level="$1"
    shift
    printf '%s [%s] [%s] %s\n' "$(date -Is)" "$level" "${MAILTAINER_PHASE:-mailtainer}" "$*" >&2
}

on_error() {
    local rc="$1" file="$2" line="$3" command="$4"
    trap - ERR
    # BASH_COMMAND is the script expression, not an expanded secret value.
    log ERROR "source=$file:$line cwd=$PWD exit=$rc command=$command"
    exit "$rc"
}

trap 'on_error "$?" "${BASH_SOURCE[0]}" "$LINENO" "$BASH_COMMAND"' ERR

run_step() {
    local operation="$1"
    shift
    log INFO "begin: $operation"
    if "$@"; then
        log INFO "done: $operation"
    else
        local rc=$? command
        printf -v command '%q ' "$@"
        log ERROR "operation=$operation source=${BASH_SOURCE[1]}:${BASH_LINENO[0]} cwd=$PWD exit=$rc command=$command"
        exit "$rc"
    fi
}
