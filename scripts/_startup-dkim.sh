#!/bin/bash

setup_dkim() {
    if [[ "${ENABLE_DKIM:-0}" != "1" ]]; then
        log INFO "outbound DKIM signing disabled (ENABLE_DKIM=0)"
        return
    fi

    DKIM_SELECTOR="${DKIM_SELECTOR:-mail}"
    DKIM_PRIVATE_KEY_FILE="${DKIM_PRIVATE_KEY_FILE:-/run/secrets/dkim_private_key}"
    if [[ ! "$DKIM_SELECTOR" =~ ^[A-Za-z0-9][A-Za-z0-9_.-]*$ ]]; then
        log ERROR "invalid DKIM_SELECTOR: expected DNS selector"
        exit 1
    fi
    DKIM_KEY_FILE="/etc/opendkim/keys/${DKIM_SELECTOR}.private"

    if [[ ! -f "$DKIM_PRIVATE_KEY_FILE" ]]; then
        log ERROR "DKIM private key file missing: $DKIM_PRIVATE_KEY_FILE (check Docker secret mount)"
        exit 1
    fi
    if [[ ! -r "$DKIM_PRIVATE_KEY_FILE" ]]; then
        log ERROR "DKIM private key file not readable: $DKIM_PRIVATE_KEY_FILE"
        exit 1
    fi

    run_step "prepare OpenDKIM directories /etc/opendkim/keys /run/opendkim" \
        install -d -o opendkim -g opendkim -m 0750 /etc/opendkim/keys /run/opendkim
    run_step "install DKIM key from $DKIM_PRIVATE_KEY_FILE to $DKIM_KEY_FILE" \
        install -o opendkim -g opendkim -m 0600 "$DKIM_PRIVATE_KEY_FILE" "$DKIM_KEY_FILE"
    run_step "validate RSA key from $DKIM_PRIVATE_KEY_FILE" \
        openssl rsa -in "$DKIM_KEY_FILE" -passin pass: -check -noout >/dev/null

    DKIM_PUBLIC_KEY="$(openssl rsa -in "$DKIM_KEY_FILE" -passin pass: -pubout -outform DER | openssl base64 -A)"
    log INFO "DKIM enabled for accepted sender domains; selector=$DKIM_SELECTOR"
    log INFO "publish TXT ${DKIM_SELECTOR}._domainkey.<domain>: v=DKIM1; k=rsa; p=$DKIM_PUBLIC_KEY"
}
