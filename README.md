# Mailtainer – IMAP/SMTP server

Postfix and Dovecot with Rspamd (SPF, DKIM, DMARC, ARC, reputation and
Bayes), ClamAV, persistent Redis and optional ACME TLS and DKIM signing.
All services run in one container; no extra public ports.

## Installation

1. Create a persistent data directory and copy the
   [account configuration](doc/mailtainer-cfg.yml) and
   [Swarm stack](doc/mailtainer-compose.yml) into it.
2. Set the hostname, account addresses, password hashes, aliases and DNS
   records. See the [DNS checklist](doc/checklist-mail-config.md).
3. Generate an outbound DKIM key if signing is enabled:

```bash
opendkim-genkey -b 2048 -s mail -d example.org
docker secret create dkim_private_key mail.private
```

Generate each password hash interactively using `mkpasswd -m SHA-512`;
prefix the resulting hash with `{SHA512-CRYPT}` in the YAML file.

```bash
docker swarm init
docker stack deploy -c /mailtainer_data/mailtainer-compose.yml mailtainer
```

Use a Swarm node with a public SMTP IP and host-mode port publishing.
Keep Redis, Rspamd's administrative interfaces and ClamAV private.

### Environment

| Name | Default | Description |
|---|---|---|
| `MAILNAME` | required | Public SMTP hostname; must match DNS and TLS certificate |
| `CONFIG_FILE` | `/data/mailtainer-cfg.yml` | YAML configuration inside the container |
| `ENABLE_LETSENCRYPT` | `0` | Request TLS certificate using HTTP challenge |
| `ENABLE_DKIM` | `0` | Sign outbound mail using OpenDKIM |
| `DKIM_SELECTOR` | `mail` | Selector for the DNS DKIM record |
| `DKIM_PRIVATE_KEY_FILE` | `/run/secrets/dkim_private_key` | Private RSA key mounted as a secret |
| `VALIDATION_ERROR` | `fail` | `ignore` logs DNS validation errors without stopping startup; invalid YAML is always fatal |
| `DEBUG` | `0` | Set to `1` for verbose Rspamd diagnostics; protect logs |

Use only `0` and `1` for boolean environment flags. SMTP AUTH requires
TLS on port 465 or STARTTLS on port 587. Ports 25 and 2525 accept inbound
mail without offering AUTH. IMAP requires TLS, including STARTTLS on 143.

With ACME disabled, provide `fullchain.pem` and `privkey.pem` under
`/data/letsencrypt/live/<MAILNAME>/` before startup. Without a certificate
Mailtainer disables IMAP and SMTP AUTH. Restart after replacing certificates.

### DNS and DKIM

When DKIM signing is enabled, the public key is derived from the mounted
private key on startup. Publish the logged TXT record for each sender domain.

```text
example.org.                TXT "v=spf1 mx -all"
mail._domainkey.example.org. TXT "v=DKIM1; k=rsa; p=..."
_dmarc.example.org.         TXT "v=DMARC1; p=reject"
```

Adjust SPF to authorize every actual outbound sender. Start with DMARC
`p=none` while verifying legitimate senders and forwarding flows.

Before applying YAML changes Mailtainer checks the SPF and DMARC TXT
records of all configured mail domains and the matching DKIM public key
when signing is enabled. Incoming DKIM verification is independent of
`ENABLE_DKIM`.

## Spam filtering

The optional `spam_filter` block in the existing account YAML defaults
to enabled filtering and automatic learning. Greylisting is off by default.
Rspamd scans mail during SMTP acceptance and sends the full message to
ClamAV. SPF hard fails contribute to the score; they are not blanket
SMTP rejects. Spam scores alone never cause permanent rejection.
Rspamd enforces published DMARC reject policies. If neither SPF nor DKIM
passes with alignment to the From domain, a DMARC rejection returns
`554 5.7.1 DMARC policy violation. Neither SPF nor DKIM passed with domain alignment.`
Rspamd appends the receiving MTA (`mx`), the IP used for authentication
checks (`ip`) and the Postfix queue ID (`qid`). For trusted relays, use the
queue ID to look up the directly connected peer in the Postfix log.

| Default | Result |
|---|---|
| Score ≥ 4 | Temporary rejection only with `greylisting: true` |
| Score ≥ 6 | Add `X-Spam: Yes` and prefix the subject with `[SPAM]` once |
| Malware detected | Reject independently of spam score |
| Virus scanner unavailable | Temporary rejection if otherwise accepted |

Authenticated SMTP submissions and local loopback mail are exempt from
spam marking at any score. Mailtainer leaves the subject unchanged and
does not add `X-Spam: Yes`. The visible From address does not establish
whether a message was submitted locally or authenticated.

Each message gets a fresh ClamAV scan, including when spam filtering is off.
Two 30-second scan attempts fit within Rspamd's 90-second task timeout.
When greylisting defers a message, the SMTP reply names greylisting and asks
for a retry. Scanner failures and task timeouts also return SMTP 4xx.

Redis uses the Ubuntu package on loopback. Its default ACL blocks administrative
commands and RESTORE. Keep other processes in the container trusted.
Redis stores the global Bayes model and greylisting state in
`/data/redis` with AOF persistence. Autolearning uses high-confidence
spam (score ≥ 15 with spam verdict) and ham (score ≤ -2 with ham verdict);
the classifier requires at least 200 learns per class before scoring.
No Dovecot or IMAP feedback hook is installed. This is automatic
statistical learning, not training an external AI service.

### Exceptions and backup MX

Insert this optional block into `mailtainer-cfg.yml` and replace the
example addresses with your own:

```yaml
spam_filter:
  enabled: true
  greylisting: false
  auto_learn: true

  trusted_relays:
    - ip: 192.0.2.10
      check_original_sender_ip: true

  exceptions:
    - name: scanner
      match:
        smtp_user: scanner@example.org
      disable_checks:
        - spf
        - greylisting

    - name: device
      match:
        sender_email: device+42@example.org

    - name: business-partner
      match:
        sender_domain: partner.example.org
        dmarc: pass
      score_adjustment: -3.0
```

| Key | Behavior |
|---|---|
| `enabled: false` | Monitor spam results without spam-score/DMARC rejection, greylisting or autolearning; ClamAV remains enforced |
| `greylisting: true` | Enable temporary SMTP rejection from score 4 when filtering is enabled. The sending server should retry later. |
| `auto_learn: false` | Stop automatic learning, retain existing Bayes data |
| `trusted_relays[].ip` | Exact IPv4/IPv6 address of the SMTP connection, not a header or broad network |
| `trusted_relays[].name` | Optional legacy name. Only the IP grants relay trust. |
| `check_original_sender_ip` | Include the IP in Rspamd's external relay map (default `true`). |
| `match.smtp_user` | Exact authenticated SMTP username, never the displayed From address |
| `disable_checks` | Allow `spf`, `greylisting`, `ip_reputation` (the native RBL group, including some domain DNSBL checks) |
| `match.sender_email` | Skip spam marking for an exact MIME From address, ignoring case. |
| `match.sender_domain` | Exact MIME From domain; requires `dmarc: pass` |
| `score_adjustment` | Negative score in [-10, 0), not an unconditional allow |

A sender address can be forged. Use `sender_email` only to suppress the
spam prefix and flag. It grants no relay access and does not override
DMARC rejections or antivirus checks.

One exception per SMTP user, sender address or partner domain. Multiple checks can be
disabled in one user exception. Partner discounts require an actual
DMARC pass and never bypass ClamAV or forced malware rejection.

For a trusted peer, Rspamd walks Received headers until it finds an IP
outside the relay map. If all IPs match, it uses the final hop. Hostnames
are not checked. This also applies to authenticated mail from those IPs.

Only trust MX servers you operate and that add their own reliable
Received header. Preserve the real SMTP peer IP; do not put a shared
NAT/proxy address in the trust list. Filter at the first public MX where
possible: rejecting mail that a backup MX has already accepted can
cause backscatter. Verify forwarding and SRS behavior before enforcing
strict DMARC.

## Configuration updates and diagnostics

On startup CloudTool applies the configuration once with `--force`.
Kickstart then runs CloudTool in watch mode. It checks the account YAML,
templates and rendered files every five seconds. Use `kick config` inside
the container to force a reload. Set `MAILTAINER_RENDER_DEBUG=1` for file logs.

YAML and DNS validation runs before rendering. CloudTool replaces changed
files atomically and records pending actions in `/run/mailtainer/config.json`.
Native checks run before service restarts. Failed reloads are retried even
if the rendered files already match. There is no multi-file rollback.

Startup, build and reload logs identify the operation, source script and
line, working directory, resource, exit code and command on failures.
Service-native errors retain their own diagnostics. YAML parsing errors
identify the source path and available line or configuration key without
printing password hashes. Use `docker service logs mailtainer_mailtainer`
for startup failures.

| File in persistent volume | Content |
|---|---|
| `/data/log/mail.log` | SMTP/IMAP, Rspamd decisions (queue ID, score, action and symbols), ClamAV, OpenDKIM |
| `/data/log/errors.log` | Warnings and errors across services |
| `/data/log/redis.log` | Redis persistence and connection errors |
| `/data/log/cron.log` | Scheduled jobs |
| `/data/log/messages` | Other syslog events |
| `/data/log/letsencrypt/letsencrypt.log` | ACME certificate requests |

Example diagnostics inside the container:

```bash
tail -n 100 /data/log/errors.log
grep 'QUEUE_ID' /data/log/mail.log
rspamadm configtest -c /etc/rspamd/rspamd.conf
rspamc stat
redis-cli PING
postfix check
```

Use queue IDs to correlate Postfix and Rspamd logs. Inspect the reported
symbol or service, not just the final SMTP error. Protect log files:
they contain mail metadata. Avoid sharing raw debug logs.

## Migration from SpamAssassin/Amavis

- Back up `/data` and your YAML file before upgrading.
- Remove the obsolete `RBL_CLIENT` environment setting. Rspamd manages
  reputation checks, including IP and domain DNSBLs.
- Existing accounts, aliases, DKIM key and Dovecot mail storage are unchanged.
- Amavis, SpamAssassin and the separate SPF policy daemon are removed.
  OpenDKIM is retained for outbound signing only. An unavailable milter
  now causes a temporary SMTP failure, rather than unfiltered delivery.
- No SpamAssassin Bayes database is imported. The new Redis model learns
  from new messages. Back up `/data/redis` together with the other data.
- Redis, Rspamd and ClamAV use loopback connections; no new public ports.

## Mail clients and images

Use IMAP with TLS on port 993 and authenticated SMTPS on port 465.
See [Thunderbird settings](doc/settings-thunderbird.png).

[GitHub container packages](https://github.com/infracamp/mailtainer/pkgs/container/mailtainer):

| Tag | Purpose |
|---|---|
| `ghcr.io/infracamp/mailtainer:1.0` | Stable release series |
| `ghcr.io/infracamp/mailtainer:1.0.x` | Fixed release |
| `ghcr.io/infracamp/mailtainer:unstable` | Development builds |

In Compose environment values, escape literal `$` as `$$`.
