# Security policy

Please report suspected vulnerabilities through GitHub's private vulnerability reporting for `gouveatech/logging`. Do not include customer records, production credentials, real log files or live tenant data in reports or test cases.

This package reduces the chance that secrets and injected content reach log destinations; it is not a data-loss-prevention system. Review [THREAT-MODEL.md](THREAT-MODEL.md) for what is guaranteed (redaction by key, bounded processing, single-line output, safe file handling) and what is best effort (secrets inside free text).

The log directory must not be writable by untrusted users, and log files must be readable only by the operators who need them.

The current `0.1.0` candidate has not been tagged or released. Security fixes are handled before any stable publication.
