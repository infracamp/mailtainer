#!/bin/bash

MAILTAINER_PHASE=build
source /opt/scripts/_logging.sh

run_step "refresh Debian package index" apt-get update
run_step "load Postfix package configuration /opt/scripts/preseed.txt" \
    bash -c 'debconf-set-selections < /opt/scripts/preseed.txt'

run_step "install mail services and filter dependencies" \
    env DEBIAN_FRONTEND=noninteractive apt-get install --no-install-recommends -q -y \
    php-cli postfix syslog-ng sasl2-bin libsasl2-2 libsasl2-modules net-tools \
    dovecot-core dovecot-imapd dovecot-lmtpd \
    rspamd redis-server clamav-daemon clamav-freshclam letsencrypt cron \
    opendkim opendkim-tools dnsutils

if ! apt-get purge -q -y 'libapache2-mod-php*'; then
    log WARNING "optional Apache PHP module purge failed; inspect apt output above"
fi
run_step "harden Apache configuration" /opt/scripts/harden-apache.sh

getent group vmail >/dev/null 2>&1 || groupadd --system vmail
id -u vmail >/dev/null 2>&1 || useradd --system --gid vmail --no-create-home --shell /usr/sbin/nologin vmail
getent group opendkim >/dev/null 2>&1 || groupadd --system opendkim
id -u opendkim >/dev/null 2>&1 || useradd --system --gid opendkim --no-create-home --shell /usr/sbin/nologin opendkim

# Use a private TCP socket for Rspamd; scan at least Postfix's 100 MB message limit.
run_step "configure /etc/clamav/clamd.conf" \
    sed -i -E '/^(TCPSocket|TCPAddr|StreamMaxLength|MaxFileSize|MaxScanSize|AlertExceedsMax|LogSyslog|LogFacility)[[:space:]]/d' \
    /etc/clamav/clamd.conf
cat >> /etc/clamav/clamd.conf <<'EOF'
TCPSocket 3310
TCPAddr 127.0.0.1
StreamMaxLength 100M
MaxFileSize 100M
MaxScanSize 200M
AlertExceedsMax yes
LogSyslog yes
LogFacility LOG_MAIL
EOF

run_step "download initial ClamAV signatures /var/lib/clamav" freshclam
run_step "configure syslog-ng capabilities /etc/default/syslog-ng" \
    sed -i 's/#SYSLOGNG_OPTS="--no-caps"/SYSLOGNG_OPTS="--no-caps"/' /etc/default/syslog-ng
