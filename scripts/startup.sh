#!/bin/bash

MAILTAINER_PHASE=startup
source /opt/scripts/_logging.sh

# Validate before starting services or requesting a certificate.
for flag in DEV_MODE DEBUG ENABLE_LETSENCRYPT ENABLE_DKIM MAILTAINER_RENDER_DEBUG; do
    case "${!flag-0}" in
        0|1) ;;
        *) log ERROR "Invalid $flag in environment, expected 0 or 1"; exit 1 ;;
    esac
done

log INFO "initialize mail server hostname=$MAILNAME data=/data"
printf '%s\n' "$MAILNAME" > /etc/mailname

run_step "create mail, certificate and log directories under /data" \
    mkdir -p /data/dovecot /data/postfix /data/letsencrypt /data/log /var/spool/postfix/private
run_step "set Dovecot data ownership /data/dovecot" chown -R vmail:vmail /data/dovecot
run_step "set Postfix data ownership /data/postfix" chown -R postfix:postdrop /data/postfix
run_step "set certificate data ownership /data/letsencrypt" chown -R root:root /data/letsencrypt
run_step "set log directory ownership /data/log" chown root:adm /data/log
chmod 0750 /data/log
run_step "create persistent Redis data directory /data/redis" \
    install -d -o redis -g redis -m 0750 /data/redis

chown postfix:root /var/spool/postfix/private
chmod 0700 /var/spool/postfix/private

source /opt/scripts/_startup-dkim.sh
setup_dkim

run_step "start syslog-ng" service syslog-ng start
run_step "start cron" service cron start

if [[ "${ENABLE_LETSENCRYPT:-0}" == "1" ]]; then
    run_step "start HTTP server for ACME challenge" service apache2 start
    /opt/scripts/letsencrypt.sh
    run_step "stop HTTP challenge server" service apache2 stop
else
    log INFO "ACME certificate request disabled (ENABLE_LETSENCRYPT=0)"
fi
