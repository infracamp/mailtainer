# DNS and SMTP checklist

- [ ] The public IP's PTR record matches `MAILNAME`; A/AAAA points back
      to the SMTP IP.
- [ ] MX records identify every public inbound mail server.
- [ ] Exactly one SPF TXT record authorizes all outbound senders
      (including any backup/relay that sends for your domain).
      Example: `v=spf1 mx ip4:192.0.2.10 -all`.
- [ ] With DKIM signing enabled, publish the startup log's public key at
      `<selector>._domainkey.<domain>` for every sender domain.
- [ ] Publish DMARC at `_dmarc.<domain>`. Start with `p=none`; use
      `p=reject` after verifying alignment of legitimate senders.
- [ ] Verify every backup MX adds an accurate Received header, preserves
      the SMTP envelope as intended and filters spam at its first ingress.
- [ ] Check that Postfix/Rspamd receive the real SMTP peer IP and that
      DNSBL queries are accepted by the configured DNS resolver.
- [ ] Verify TLS and SMTP/IMAP authentication on the published ports.

On a failed configuration update, inspect the startup/service logs and
`/data/log/errors.log`. See [README](../README.md) for diagnostic commands.
