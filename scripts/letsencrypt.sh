#!/bin/bash

MAILTAINER_PHASE=acme
source /opt/scripts/_logging.sh

if [[ "${ENABLE_LETSENCRYPT:-0}" == "1" ]]; then
    run_step "request/renew TLS certificate for $MAILNAME (log: /data/log/letsencrypt/letsencrypt.log)" \
        certbot certonly -n --config-dir /data/letsencrypt --logs-dir /data/log/letsencrypt \
        --agree-tos -m "admin@$MAILNAME" --webroot -w /opt/www/ -d "$MAILNAME"
fi
