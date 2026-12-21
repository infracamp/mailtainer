#!/bin/bash

MAILTAINER_PHASE=services
source /opt/scripts/_logging.sh

wait_for_redis() {
    local attempt
    for attempt in $(seq 1 60); do
        if timeout 3 redis-cli -h 127.0.0.1 PING 2>/dev/null | grep -qx PONG; then
            return 0
        fi
        sleep 2
    done
    log ERROR "Redis did not answer PING on 127.0.0.1:6379; check /etc/redis/redis.conf, /data/redis and /data/log/redis.log"
    return 1
}

clamd_running() {
    local pid
    [[ -r /run/clamav/clamd.pid ]] || return 1
    read -r pid < /run/clamav/clamd.pid || return 1
    [[ "$pid" =~ ^[0-9]+$ && -r "/proc/$pid/comm" ]] || return 1
    [[ "$(<"/proc/$pid/comm")" == clamd ]]
}

wait_for_clamd() {
    local attempt
    for attempt in $(seq 1 60); do
        if clamd_running && timeout 3 bash -c 'exec 3<>/dev/tcp/127.0.0.1/3310; printf "nPING\n" >&3; IFS= read -r reply <&3; [[ "$reply" == PONG ]]' \
            >/dev/null 2>&1; then
            return 0
        fi
        sleep 2
    done
    log ERROR "ClamAV did not answer PING on 127.0.0.1:3310; check /etc/clamav/clamd.conf and /data/log/mail.log"
    return 1
}

wait_for_rspamd() {
    local attempt
    for attempt in $(seq 1 15); do
        if timeout 5 rspamc -h 127.0.0.1:11334 stat >/dev/null 2>&1; then
            return 0
        fi
        sleep 2
    done
    log ERROR "Rspamd controller did not respond at 127.0.0.1:11334; check /etc/rspamd and /data/log/mail.log"
    return 1
}

run_step "validate syslog-ng configuration /etc/syslog-ng/syslog-ng.conf" \
    syslog-ng --syntax-only -f /etc/syslog-ng/syslog-ng.conf
run_step "validate Rspamd configuration /etc/rspamd/rspamd.conf" \
    rspamadm configtest -c /etc/rspamd/rspamd.conf
run_step "compile Postfix domains /etc/postfix/virtual_domains" postmap hash:/etc/postfix/virtual_domains
run_step "compile Postfix aliases /etc/postfix/virtual_aliases" postmap hash:/etc/postfix/virtual_aliases
run_step "validate Postfix configuration /etc/postfix/main.cf /etc/postfix/master.cf" postfix check
run_step "validate Dovecot configuration /etc/dovecot/dovecot.conf (template /opt/etc/dovecot/dovecot.conf.php; Dovecot $(dovecot --version))" \
    doveconf -c /etc/dovecot/dovecot.conf -n >/dev/null

run_step "restart syslog-ng; persistent logs /data/log" service syslog-ng restart
run_step "start Redis /etc/redis/redis.conf (data /data/redis)" service redis-server start
run_step "wait for Redis readiness" wait_for_redis
run_step "start ClamAV signature updates" service clamav-freshclam start
# A second clamd can overwrite the live PID file before its bind fails.
if ! clamd_running; then
    run_step "start ClamAV daemon /etc/clamav/clamd.conf" service clamav-daemon start
fi
run_step "wait for ClamAV readiness" wait_for_clamd
run_step "restart Rspamd; config /etc/rspamd, log /data/log/mail.log" service rspamd restart
run_step "wait for Rspamd readiness" wait_for_rspamd

if [[ "${ENABLE_DKIM:-0}" == "1" ]]; then
    run_step "restart OpenDKIM /etc/opendkim.conf" service opendkim restart
fi
mkdir -p /var/spool/postfix/private
chown postfix:root /var/spool/postfix/private
chmod 0700 /var/spool/postfix/private
run_step "restart Dovecot /etc/dovecot/dovecot.conf" service dovecot restart
run_step "restart Postfix /etc/postfix/main.cf" service postfix restart
run_step "check Postfix status" postfix status
run_step "check Dovecot auth socket /var/spool/postfix/private/auth" test -S /var/spool/postfix/private/auth
run_step "check Dovecot LMTP socket /var/spool/postfix/private/dovecot-lmtp" test -S /var/spool/postfix/private/dovecot-lmtp
