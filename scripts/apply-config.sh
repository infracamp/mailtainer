#!/bin/bash

MAILTAINER_PHASE=config
source /opt/scripts/_logging.sh

state_dir=/run/mailtainer
mkdir -p "$state_dir"

# Keep the lock in flock, not in the service processes started below.
if [[ "${1:-}" != --locked ]]; then
    exec flock --exclusive --close "$state_dir/config.lock" "$0" --locked "${1:-force}"
fi
mode="${2:-force}"
config_file="${CONFIG_FILE:-/data/mailtainer-cfg.yml}"
last_applied="$state_dir/applied.sha256"

if [[ ! -f "$config_file" || ! -r "$config_file" ]]; then
    log ERROR "cannot read configuration file $config_file (missing or unreadable)"
    exit 1
fi
digest="$(sha256sum < "$config_file")"
digest="${digest%% *}"
if [[ "$mode" == update && -f "$last_applied" && "$(cat "$last_applied")" == "$digest" ]]; then
    exit 0
fi

run_step "validate configuration and domain DNS from $config_file" \
    /opt/src/bin/validata-domain-config.php
run_step "render $config_file using /opt/etc into /etc" \
    /opt/vendor/bin/cloudtool --autoload /opt/src/bootstrap.php --tpldir /opt/etc --target /etc

# A concurrent write during generation must not be marked as applied.
after="$(sha256sum < "$config_file")"
if [[ "${after%% *}" != "$digest" ]]; then
    log WARNING "configuration changed during rendering: $config_file; retry on next run"
    exit 1
fi

/opt/scripts/restart-services.sh
printf '%s\n' "$digest" > "$last_applied"
log INFO "configuration successfully applied: $config_file"
