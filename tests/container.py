"""Exercise the actual production image with disposable synthetic mail data.

This integration test runs on the CI runner outside the container. Python's
standard library builds MIME messages and provides SMTP and IMAP clients,
so Mailtainer needs no extra PHP mail libraries for end-to-end testing.
The configuration unit tests in unit.php exercise the PHP classes directly.
"""

import base64
import email.message
import email.parser
import email.policy
import imaplib
import json
import os
import pathlib
import re
import smtplib
import ssl
import subprocess
import tempfile
import time
import uuid

import dkim

TLS = ssl.create_default_context()
NAME = "mailtainer-ci"
STATE = "/run/mailtainer/config.json"
CLOUDTOOL = ("/opt/vendor/bin/cloudtool", "--autoload", "/opt/src/bootstrap.php",
             "--tpldir", "/opt/etc", "--target", "/etc")
ACCOUNT = "test@ci.invalid"
ALIAS = "alias@ci.invalid"
PASSWORD = "mailtainer-ci-only"
# Public, harmless antivirus test pattern (not executable malware).
EICAR = r"X5O!P%@AP[4\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*"
GTUBE = "XJS*C4JDBQADN1.NSBN3*2IDNEN*GTUBE-STANDARD-ANTI-UBE-TEST-EMAIL*C.34X"


def docker(*args, check=True, input=None):
    result = subprocess.run(
        ["docker", *args], input=input, text=True, stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT, timeout=300,
    )
    if check and result.returncode:
        raise RuntimeError(f"docker {' '.join(args)} exit={result.returncode}: {result.stdout}")
    return result


def inside(*args, check=True, input=None):
    return docker("exec", "-i", NAME, *args, check=check, input=input)


def expect(condition, message):
    if not condition:
        raise AssertionError(message)
    print(f"PASS: {message}", flush=True)


def config(enabled=False, invalid=False):
    flag = '"false"' if invalid else str(enabled).lower()
    return f"""postmaster: {ACCOUNT}
accounts:
  - account: {ACCOUNT}
    passwordHash: '{{PLAIN}}{PASSWORD}'
    aliases:
      - {ALIAS}
spam_filter:
  enabled: {flag}
  auto_learn: false
  trusted_relays:
    - ip: 192.0.2.10
  exceptions:
    - name: ci-device
      match:
        sender_email: device+42@external.invalid
    - name: ci-partner
      match:
        sender_domain: partner.invalid
        dmarc: pass
      score_adjustment: -3
    - name: ci-user
      match:
        smtp_user: {ACCOUNT}
      disable_checks: [spf, greylisting]
"""


def write_config(path, text):
    temporary = path.with_suffix(".tmp")
    temporary.write_text(text)
    temporary.replace(path)


def port(number):
    return int(docker("port", NAME, f"{number}/tcp").stdout.strip().rsplit(":", 1)[1])


def applied():
    result = inside("cat", STATE, check=False)
    return json.loads(result.stdout).get("applied") if result.returncode == 0 else None


def wait_ready():
    deadline = time.monotonic() + 240
    last = ""
    while time.monotonic() < deadline:
        status = docker("inspect", "-f", "{{.State.Status}}", NAME).stdout.strip()
        if status != "running":
            raise RuntimeError(f"production entrypoint stopped: state={status}")
        if applied():
            try:
                with smtplib.SMTP("127.0.0.1", port(25), timeout=5) as smtp:
                    smtp.ehlo()
                with imaplib.IMAP4("127.0.0.1", port(143), timeout=5) as imap:
                    imap.noop()
                expect(inside("redis-cli", "PING").stdout.strip() == "PONG", "Redis readiness")
                return
            except (OSError, smtplib.SMTPException, imaplib.IMAP4.error) as error:
                last = str(error)
        time.sleep(2)
    raise RuntimeError(f"startup timed out: SMTP/IMAP readiness failed; last={last}")


def send(subject, body, attachment=None):
    message = email.message.EmailMessage()
    message["From"] = ALIAS
    message["To"] = ALIAS
    message["Subject"] = subject
    message.set_content(body)
    if attachment:
        message.add_attachment(attachment.encode("ascii"), maintype="application",
                               subtype="octet-stream", filename="antivirus-test.txt")
    with smtplib.SMTP("127.0.0.1", port(587), local_hostname="client.ci.invalid", timeout=200) as smtp:
        smtp.starttls(context=TLS)
        smtp.login(ACCOUNT, PASSWORD)
        smtp.send_message(message)


def wait_mail(subject, *, expect_spam=False):
    deadline = time.monotonic() + 60
    while time.monotonic() < deadline:
        with imaplib.IMAP4("127.0.0.1", port(143), timeout=10) as imap:
            imap.starttls(ssl_context=TLS)
            imap.login(ACCOUNT, PASSWORD)
            imap.select("INBOX", readonly=True)
            result, data = imap.search(None, "SUBJECT", f'"{subject}"')
            if result == "OK" and data[0]:
                status, data = imap.fetch(data[0].split()[-1], "(BODY.PEEK[])")
                expect(status == "OK", "fetch complete delivered message")
                raw = data[0][1]
                parsed = email.parser.BytesHeaderParser(policy=email.policy.default).parsebytes(raw)
                expected_subject = f"[SPAM] {subject}" if expect_spam else subject
                expect(parsed.get_all("Subject") == [expected_subject],
                       f"expected subject {expected_subject!r}, got {parsed.get_all('Subject')!r}")
                flags = parsed.get_all("X-Spam", [])
                expect(flags == (["Yes"] if expect_spam else []),
                       f"expected spam={expect_spam}, got X-Spam headers {flags!r}")
                return raw
        time.sleep(2)
    raise AssertionError(f"LMTP/IMAP delivery failed: alias={ALIAS}, subject={subject}")


def install_filter_fixtures():
    # CloudTool renders these test-only rules with the next account update.
    root = "/opt/etc/rspamd/local.d/"
    inside("tee", "-a", root + "regexp.conf", input="""
MAILTAINER_CI_SPAM {
    re = 'X-Mailtainer-CI=/^(high-score|dmarc-reject)$/H';
    score = 30.0;
}
""")
    inside("tee", "-a", root + "settings.conf.php", input="""
ci_dmarc {
    header = { X-Mailtainer-CI = "dmarc-reject"; }
    symbols = ["DMARC_POLICY_REJECT"];
    apply { actions { reject = 15.0; } }
}
""")


def verify_submission(raw, public_key):
    # Resolve only the expected signing domain and selector, without public DNS.
    def lookup(name, timeout=5):
        if name.lower().rstrip(b".") == b"mail._domainkey.ci.invalid":
            return b"v=DKIM1; k=rsa; p=" + base64.b64encode(public_key)
        return None

    expect(dkim.verify(raw, dnsfunc=lookup),
           "valid DKIM signature on authenticated submission (d=ci.invalid, s=mail)")
    expect(not dkim.verify(raw + b"Changed body\r\n", dnsfunc=lookup),
           "DKIM verification rejects a modified body")


def check_submission_marking(public_key):
    message = email.message.EmailMessage()
    message["From"] = ALIAS
    message["To"] = ALIAS
    message["X-Mailtainer-CI"] = "high-score"
    message.set_content("Synthetic high-score submission test.")

    subject = f"Authenticated CI {uuid.uuid4()}"
    message["Subject"] = subject
    with smtplib.SMTP("127.0.0.1", port(587), local_hostname="client.ci.invalid", timeout=200) as smtp:
        smtp.starttls(context=TLS)
        smtp.login(ACCOUNT, PASSWORD)
        smtp.send_message(message)
    verify_submission(wait_mail(subject), public_key)

    subject = f"Local CI {uuid.uuid4()}"
    message.replace_header("Subject", subject)
    inside("/usr/sbin/sendmail", "-i", "-f", ALIAS, ALIAS, input=message.as_string())
    wait_mail(subject)


def check_spam_delivery():
    message = email.message.EmailMessage()
    message["From"] = "device+43@external.invalid"
    message["To"] = ALIAS
    message["X-Mailtainer-CI"] = "high-score"
    message.set_content("Synthetic high-score delivery test.")
    for prefix in ("", "[SPAM] "):
        subject = f"Spam CI {uuid.uuid4()}"
        del message["Subject"]
        message["Subject"] = prefix + subject
        with smtplib.SMTP("127.0.0.1", port(25), local_hostname="client.ci.invalid", timeout=200) as smtp:
            smtp.send_message(message)
        wait_mail(subject, expect_spam=True)

    # Keep the envelope sender unchanged to exercise the MIME From selector.
    message.replace_header("From", "Device <Device+42@external.invalid>")
    subject = f"Exempt CI {uuid.uuid4()}"
    message.replace_header("Subject", subject)
    with smtplib.SMTP("127.0.0.1", port(25), local_hostname="client.ci.invalid", timeout=200) as smtp:
        smtp.send_message(message, from_addr="sender@external.invalid")
    wait_mail(subject)

    message.replace_header("X-Mailtainer-CI", "dmarc-reject")
    with smtplib.SMTP("127.0.0.1", port(25), local_hostname="client.ci.invalid", timeout=200) as smtp:
        try:
            smtp.send_message(message)
        except smtplib.SMTPDataError as error:
            reply = error.smtp_error
            expect(error.smtp_code == 554 and reply.startswith(
                b"5.7.1 DMARC policy violation. Neither SPF nor DKIM passed with domain alignment. "),
                f"DMARC rejection identifies authentication failure: {reply!r}")
            expect(re.search(rb" mx=mx\.ci\.invalid ip=[0-9a-fA-F:.]+ "
                             rb"qid=[A-Za-z0-9]+$", reply)
                   and len(reply) <= 506, f"DMARC reply identifies MX, source IP and queue: {reply!r}")
        else:
            raise AssertionError("SMTP accepted a forced DMARC rejection")

        message.add_attachment(EICAR.encode("ascii"), maintype="application",
                               subtype="octet-stream", filename="antivirus-test.txt")
        try:
            smtp.send_message(message)
        except smtplib.SMTPDataError as error:
            expect(error.smtp_code == 554 and b"Malware detected" in error.smtp_error,
                   f"malware takes precedence over DMARC: {error.smtp_error!r}")
        else:
            raise AssertionError("SMTP accepted malware during a DMARC rejection")


def expect_rejected(subject, body, attachment=None, antivirus=False):
    try:
        send(subject, body, attachment)
    except smtplib.SMTPDataError as error:
        expect(500 <= error.smtp_code < 600, f"{subject}: permanent SMTP rejection ({error.smtp_code})")
        if antivirus:
            expect(any(word in error.smtp_error.lower() for word in (b"malware", b"virus", b"eicar")),
                   f"{subject}: rejection identifies antivirus: {error.smtp_error!r}")
        return
    raise AssertionError(f"{subject}: SMTP accepted a message that should be rejected")


def check_access():
    with smtplib.SMTP("127.0.0.1", port(25), local_hostname="client.ci.invalid", timeout=15) as smtp:
        smtp.ehlo()
        expect(not smtp.has_extn("auth"), "no AUTH on public SMTP")
        code, reply = smtp.mail("sender@external.invalid")
        expect(code == 250, f"external envelope sender accepted ({code})")
        code, reply = smtp.rcpt("recipient@other.invalid")
        expect(400 <= code < 600 and b"relay access denied" in reply.lower(),
               f"unauthenticated relay denied ({code} {reply!r})")
    with smtplib.SMTP("127.0.0.1", port(587), timeout=15) as smtp:
        smtp.ehlo()
        expect(smtp.has_extn("starttls") and not smtp.has_extn("auth"), "AUTH requires STARTTLS")
    with imaplib.IMAP4("127.0.0.1", port(143), timeout=10) as imap:
        expect("LOGINDISABLED" in imap.capabilities, "IMAP blocks plaintext login")
    expect("auth_verbose_passwords = no" in inside("cat", "/etc/dovecot/dovecot.conf").stdout.splitlines(),
           "Dovecot password logging disabled")
    expect("NOPERM" in inside("redis-cli", "CONFIG", "GET", "port", check=False).stdout,
           "Redis administration restricted")


def expect_tempfail(reason):
    try:
        send(f"{reason} {uuid.uuid4()}", "Synthetic scanner availability test.")
    except smtplib.SMTPResponseException as error:
        expect(400 <= error.smtp_code < 500, f"{reason}: temporary rejection ({error.smtp_code})")
        return
    except smtplib.SMTPRecipientsRefused as error:
        code, reply = error.recipients[ALIAS]
        expect(400 <= code < 500, f"{reason}: temporary rejection ({code} {reply!r})")
        return
    raise AssertionError(f"SMTP accepted mail during {reason}")


def check_filter_failures():
    pid = inside("cat", "/run/clamav/clamd.pid").stdout.strip()
    expect(pid.isdigit() and int(pid) > 1, "ClamAV PID available")
    inside("bash", "-c", 'kill -STOP "$1"', "clamd", pid)
    try:
        expect_tempfail("ClamAV timeout")
    finally:
        inside("bash", "-c", 'kill -CONT "$1"', "clamd", pid)
    inside("service", "clamav-daemon", "stop")
    expect_tempfail("ClamAV offline")
    inside("service", "rspamd", "stop")
    expect_tempfail("Rspamd offline")


def main():
    with tempfile.TemporaryDirectory(prefix="mailtainer-ci-") as directory:
        root = pathlib.Path(directory)
        root.chmod(0o755)  # vmail and Redis must traverse the mounted directory.
        certs = root / "letsencrypt/live/mx.ci.invalid"
        certs.mkdir(parents=True)
        cert = certs / "fullchain.pem"
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "1",
                        "-subj", "/CN=mx.ci.invalid", "-addext", "subjectAltName=IP:127.0.0.1",
                        "-keyout", str(certs / "privkey.pem"), "-out", str(cert)], check=True)
        TLS.load_verify_locations(cafile=str(cert))
        key = root / "dkim.private"
        subprocess.run(["openssl", "genrsa", "-out", str(key), "2048"], check=True)
        public_key = subprocess.check_output(
            ["openssl", "rsa", "-in", str(key), "-pubout", "-outform", "DER"])
        fixture = root / "mailtainer-cfg.yml"
        write_config(fixture, config())
        try:
            docker("run", "-d", "--name", NAME, "--hostname", "mx.ci.invalid",
                   "-p", "127.0.0.1::25", "-p", "127.0.0.1::143", "-p", "127.0.0.1::587",
                   "-v", f"{root}:/data",
                   "-e", "MAILNAME=mx.ci.invalid", "-e", "CONFIG_FILE=/data/mailtainer-cfg.yml",
                   "-e", "ENABLE_LETSENCRYPT=0", "-e", "ENABLE_DKIM=1",
                   "-e", "DKIM_PRIVATE_KEY_FILE=/data/dkim.private", "-e", "DKIM_SELECTOR=mail",
                   "-e", "VALIDATION_ERROR=ignore", "-e", "MAILTAINER_RENDER_DEBUG=1",
                   "mailtainer:test")
            wait_ready()
            expect("lmtp:unix:private/dovecot-lmtp" in inside("postconf", "-h", "virtual_transport").stdout,
                   "Postfix uses Dovecot LMTP")
            expect("127.0.0.1:11332" in inside("postconf", "-h", "smtpd_milters").stdout,
                   "Postfix uses Rspamd milter")
            expect("test@ci.invalid" in inside("postmap", "-q", ALIAS, "hash:/etc/postfix/virtual_aliases").stdout,
                   "configured alias resolves to mailbox")
            expect("autolearn = false" in inside("cat", "/etc/rspamd/local.d/classifier-bayes.conf").stdout,
                   "auto_learn=false rendered")
            expect("greylist = null" in inside("cat", "/etc/rspamd/local.d/settings.conf").stdout,
                   "configured authenticated exception rendered")
            check_access()
            subject = f"Mailtainer CI {uuid.uuid4()}"
            send(subject, "Synthetic integration test.")
            wait_mail(subject)
            expect(True, "SMTP authentication, alias delivery and IMAP retrieval")
            expect_rejected("EICAR", "Antivirus test", EICAR, antivirus=True)

            digest = applied()
            write_config(fixture, config(invalid=True))
            result = inside(*CLOUDTOOL, "--force", check=False)
            expect(result.returncode != 0, "invalid config rejected")
            expect('spam_filter.enabled: expected true or false; value="false"' in result.stdout,
                   "invalid config reports key and value")
            expect(applied() == digest,
                   "invalid config not recorded as applied")

            install_filter_fixtures()
            write_config(fixture, config(enabled=True))
            deadline = time.monotonic() + 180
            while time.monotonic() < deadline:
                current = applied()
                if current and current != digest:
                    break
                time.sleep(2)
            else:
                raise RuntimeError("CloudTool did not apply the corrected configuration")
            greylist = inside("cat", "/etc/rspamd/local.d/greylist.conf").stdout
            expect('Temporarily deferred by greylisting; please retry later' in greylist,
                   "greylisting reply explains the deferral and requests a retry")
            expect("enabled = false" in greylist
                   and "greylist = null" in inside("cat", "/etc/rspamd/local.d/actions.conf").stdout,
                   "greylisting disabled by default even when spam filtering is enabled")
            actions = inside("cat", "/etc/rspamd/local.d/actions.conf").stdout.splitlines()
            expect("reject = null;" in actions and "add_header = 6.0;" in actions,
                   "spam scores only trigger a header")
            relay = inside("rspamadm", "configdump", "external_relay").stdout
            expect("192.0.2.10" in relay and "ip_map" in relay, "native IP relay map loaded")
            check_spam_delivery()
            check_submission_marking(public_key)
            expect_rejected("GTUBE", GTUBE)

            inside("redis-cli", "SET", "mailtainer:ci:persistence", "test")
            check_filter_failures()
            docker("restart", NAME)
            wait_ready()
            expect(inside("redis-cli", "GET", "mailtainer:ci:persistence").stdout.strip() == "test",
                   "Redis survives container restart")
            wait_mail(subject)
            expect(True, "mail survives container restart")
        except Exception:
            print(docker("logs", "--tail", "300", NAME, check=False).stdout, flush=True)
            for log in ("mail.log", "errors.log", "dovecot.log", "redis.log"):
                result = subprocess.run(["sudo", "tail", "-c", "20000", str(root / "log" / log)],
                                        capture_output=True, text=True, errors="replace", timeout=10)
                if result.returncode == 0:
                    print(f"--- {log} ---")
                    print(result.stdout)
            raise
        finally:
            docker("rm", "-f", NAME, check=False)
            # Daemons created files with service UIDs inside the bind mount.
            subprocess.run(["sudo", "chown", "-R", f"{os.getuid()}:{os.getgid()}", str(root)],
                           check=True, timeout=30)


if __name__ == "__main__":
    main()
