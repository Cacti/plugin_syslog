# Recommendation Catalogue Sources

The `docs/*.json.gz` files are catalogues in the `syslog-recommendations` format (version 1) that can be
imported manually. All three are openly licensed: each record's `reference` field links to the document or page
it came from, and each file's `.license` file and JSON `license` field give its license.

Catalogues for network vendors are not shipped; sites build them for their own use with the scripts described
in [VENDOR_COLLECTORS.md](VENDOR_COLLECTORS.md).

## Build

The final step is `contrib/recommendations/build_catalogues.py`. It is run once per catalogue, with the
extracted JSON on standard input (`build_catalogues.py linux < linux.json`), and writes `docs/<name>.json.gz`.
`contrib/recommendations/extract_systemd_catalog.py` produces the extracted JSON for `linux` (see [Linux](#linux)),
`contrib/recommendations/extract_wazuh_rules.py` for `linux-wazuh` (see [Linux (Wazuh)](#linux-wazuh)), and
`linux-curated` is built from `contrib/recommendations/linux-curated.json` (see [Linux (curated)](#linux-curated)).
For each catalogue it:

1. Reads the extracted JSON (envelope `{"format":"syslog-recommendations","version":1,"recommendations":[...]}`).
2. Drops records that have neither an `explanation` nor a `recommended_action` (both empty after trimming),
   because the importer rejects them.
3. Drops case-insensitive duplicate identifiers. The first occurrence is kept.
4. Keeps these 8 fields, in this order: `vendor`, `identifier`, `component`, `severity`, `message`,
   `explanation`, `recommended_action`, `reference`. Missing fields become `""`, or `null` for `severity`.
   The pattern-record fields `regex` and `program` follow when they are set.
5. Writes UTF-8 JSON with 2-space indentation (`ensure_ascii=False`) and a trailing newline, compressed with
   gzip level 9, `mtime=0` and an empty file name, so the output is reproducible.
6. Adds the `copyright`, `license` (SPDX expression), `license_url` and `source` fields from the `LICENSING`
   table to the document, and writes the same copyright and license as SPDX tags to
   `docs/<name>.json.gz.license`. `build_catalogues.py --metadata-only <name>` refreshes only these, keeping
   the shipped records exactly.

The lookup tokenizer regex used to check every identifier is `%?[A-Za-z0-9_](?:[A-Za-z0-9_.\/-]*[A-Za-z0-9_])?`.

## Linux

**Records: 102** (systemd's own journal messages: units and jobs, PID 1, journald, logind sessions and seats,
core dumps, the OOM killer, sleep and shutdown, time and time zone changes, resolved DNSSEC, machined, the
watchdog, TPM and portable services).

| Document | Release | License | URL | Retrieved |
|---|---|---|---|---|
| systemd journal message catalog (`catalog/systemd.catalog.in`) | systemd v262.2 | LGPL-2.1-or-later | https://github.com/systemd/systemd/blob/v262.2/catalog/systemd.catalog.in | 2026-12-03 |
| Journal Message Catalogs (catalog format) | current | | https://systemd.io/CATALOG/ | 2026-12-03 |

Build:

```shell
curl -fsSL https://raw.githubusercontent.com/systemd/systemd/v262.2/catalog/systemd.catalog.in -o systemd.catalog.in
contrib/recommendations/extract_systemd_catalog.py \
  https://github.com/systemd/systemd/blob/v262.2/catalog/systemd.catalog.in < systemd.catalog.in > linux.json
contrib/recommendations/build_catalogues.py linux < linux.json
```

- **Identifier:** the journal `MESSAGE_ID`, 32 lower-case hexadecimal digits. Plain syslog does not carry it, so
  the sending host's forwarder must append it to the message as `MESSAGE_ID=<id>` (see Linux and systemd
  message IDs in the README). For example,
  `Dec  3 10:46:17 web01 systemd[1]: Failed to start nginx.service - A high performance web server. MESSAGE_ID=be02cf6855d2428ba40df7e9d022f03d`
  gives `be02cf6855d2428ba40df7e9d022f03d`.
- **Fields:** `message` is the entry's `Subject`, `component` its `Defined-By` (`systemd` for every record) and
  `explanation` its prose with the 76-column line wrapping joined into paragraphs. `Documentation` headers are
  appended to the explanation. `severity` is `null` because catalog entries have no priority, and
  `recommended_action` is empty because systemd puts any advice in the prose.
- **Gaps and notes:**
  - `@FIELD@` placeholders, such as `@UNIT@` or `@COREDUMP_PID@`, are journal field names that `journalctl -x`
    fills in. They are kept as published.
  - 20 entries, mostly fatal PID 1 errors such as `Init received fatal signal and dumped core`, have a Subject
    but no prose. Their Subject is used as the explanation.
  - Only the English entries are used. The catalog's translations (`systemd.<locale>.catalog.in`) are not.
  - Catalogs shipped by other packages in `/usr/lib/systemd/catalog/`, such as dbus-broker's, are not included.
  - Most Linux services (sshd, the kernel, postfix and so on) log without a `MESSAGE_ID`, so they are not covered.
    `docs/linux-wazuh.json.gz` covers them with pattern records.

## Linux (Wazuh)

**Records: 411** pattern records from 315 Wazuh rules: core Linux 133, network services 160, mail 71, databases
and applications 47. 328 records name a program, and 83 match the message text alone.

| Document | Release | License | URL | Retrieved |
|---|---|---|---|---|
| Wazuh ruleset rules (`ruleset/rules/*.xml`) and decoders (`ruleset/decoders/*.xml`) | Wazuh v4.14.11 | GPL-2.0 (© Wazuh Inc.; portions © Trend Micro Inc., from OSSEC) | https://github.com/wazuh/wazuh/tree/v4.14.11/ruleset | 2026-12-03 |
| Wazuh rules syntax and regular expression syntax (OS_Match, OS_Regex, PCRE2) | current | | https://documentation.wazuh.com/current/user-manual/ruleset/ruleset-xml-syntax/regex.html | 2026-12-03 |

Build:

```shell
git clone --depth 1 --branch v4.14.11 --filter=blob:none --sparse https://github.com/wazuh/wazuh.git wazuh
git -C wazuh sparse-checkout set ruleset/rules ruleset/decoders
contrib/recommendations/extract_wazuh_rules.py v4.14.11 wazuh/ruleset > linux-wazuh.json
contrib/recommendations/build_catalogues.py linux-wazuh < linux-wazuh.json
```

The converted rule files are listed by group in `GROUPS` in `extract_wazuh_rules.py`:

- **Core Linux:** syslog (including kernel, su, sudo, cron and user management), PAM, sshd, systemd, firewalld,
  Dropbear, AppArmor, auditd, USB and Docker.
- **Mail:** Sendmail, Postfix, spamd, imapd, MailScanner, Courier, Dovecot, vm-pop3d, vpopmail, OpenSMTPD and Exim.
- **Network services:** telnetd, arpwatch, ftpd, ProFTPD, Pure-FTPd, vsftpd, BIND (named), Samba (smbd), racoon,
  Apache, nginx, Squid, Unbound and OpenVPN.
- **Databases and applications:** MySQL, PostgreSQL, ClamAV, Puppet, Redis, FreeIPA, MongoDB and MariaDB.

- **Identifier:** `wazuh-<rule id>`, such as `wazuh-5710`. A rule gets one record per program its variants
  (several decoder programs or several parent rules) name, with `-2`, `-3`, ... appended. Variants with the same
  program are joined into one pattern, `(?:A)|(?:B)`, and a program-bound variant is dropped when its conditions
  include all of an any-program variant's. Because every record of a rule has the same message and explanation,
  the plugin shows each rule at most once for a message.
- **Pattern:** the rule's own `<match>` and `<regex>` and those it inherits through `if_sid` and `decoded_as`
  (including the decoder's `prematch`) are combined into one PCRE pattern. A single condition is used as is.
  Several conditions become lookaheads tested from the start of the message, `^(?=.*?A)(?=.*?B)`, with
  `(?!...)` for negated ones. OS_Match and OS_Regex are compiled case-insensitive by Wazuh, so their conversions
  start with `(?i)`; PCRE2 expressions are kept as written. OS_Regex classes are expanded (`\w` to
  `[A-Za-z0-9@_-]`, `\s` to a space, `\p` to its punctuation set, `\.` to any character) and its `$VARIABLE`s
  from `0010-rules_config.xml` are substituted.
- **Program:** from the rule's or its decoder's `program_name`. `^name$` gives `name`, `^name` gives `name*`,
  `name$` gives `*name` and a bare `name` gives `*name*`, using the `*` wildcards that pattern records accept.
- **Severity:** from the Wazuh level: 12 and above Critical (2), 10-11 Error (3), 7-9 Warning (4), 4-6 Notice
  (5), 1-3 Informational (6).
- **Fields:** `message` is the rule description, with its `<description>` elements joined as Wazuh does and
  `$(field)` placeholders written as `[field]`. `explanation` is
  the description, any `<info>` text, and the rule's ID, group, level, Wazuh groups (compliance-mapping groups
  omitted) and MITRE ATT&CK techniques. `reference` links to the rule's line in the Wazuh repository, followed by
  any `<info type="link">` URLs. `recommended_action` is empty because Wazuh documents none.
- **Order:** records are written program-bound first, then most severe first. The plugin tries pattern records in
  import order and shows at most three recommendations, so specific rules come before generic ones.
- **Filtering and gaps:**
  - Skipped: 203 level 0 rules (grouping and ignore rules), 195 rules that need correlation (`frequency`,
    `if_matched_sid`, `same_*`) or values a Wazuh decoder extracted (`srcip`, `user`, `field`, `url`, ...), 2 with
    no message condition, and rule 1002, which matches any message containing a common word such as error,
    failed or denied.
  - Wazuh applies rules to the message after the syslog header, which matches the message the plugin stores. Rules
    written for log files rather than syslog (for example MySQL's `MySQL log:` prefix or Apache error-log
    timestamps) are converted but rarely match syslog messages.
  - OS_Regex does not backtrack, but PCRE does, so a converted pattern can match slightly more than the original
    rule.
  - The descriptions are short, and no recommended actions are provided.
    `docs/linux-curated.json.gz` adds actions for the most important messages.

## Linux (curated)

**Records: 70** hand-written pattern recommendations, every one with an explanation and a recommended action.
They were written for this plugin, are covered by its GPL-2.0-or-later license, and are maintained in
`contrib/recommendations/linux-curated.json`. Each record's `reference` links to the Linux kernel documentation,
man page or project documentation it relies on (docs.kernel.org, man7.org, manpages.debian.org, chrony,
ntp.org, rsyslog, btrfs). The links were checked on 2026-12-03.

Build:

```shell
contrib/recommendations/build_catalogues.py linux-curated < contrib/recommendations/linux-curated.json
```

| Area | Records |
|---|---|
| Memory: OOM kills (system and cgroup), OOM with nothing to kill, page allocation failures | 4 |
| CPU and crashes: soft and hard lockups, hung tasks, RCU stalls, panics, oopses, segfaults | 7 |
| Hardware: thermal throttling and critical temperature, machine checks, EDAC corrected and uncorrected errors | 5 |
| Storage: block, buffer, SATA, SCSI medium and NVMe errors, SMART, multipath, NFS, iSCSI | 12 |
| Filesystems and RAID: ext4, XFS and Btrfs errors, read-only remounts, full filesystems, md and mdadm events | 8 |
| Network: link down, bonding, transmit timeouts, NIC hangs, conntrack, SYN floods, neighbour and TCP memory, duplicate addresses, martians | 11 |
| Time: chrony, ntpd, unstable clock source | 4 |
| Security: sshd, sudo, pam_faillock, SELinux, AppArmor, audit backlog | 9 |
| Services and logging: systemd unit failures, restart loops, crashes, core dumps, journald and rsyslog message loss, file and process limits | 10 |

- **Identifier:** `linux-<topic>`, such as `linux-oom-kill`.
- **Pattern and program:** written against the message as the plugin stores it, without the syslog header.
  Kernel messages use the program `kernel`. Patterns allow for the optional `[seconds.micro]` timestamp some
  kernel messages carry, and `sshd*` also matches `sshd-session`.
- **Samples:** every record lists one or more realistic messages under `samples` (113 in total), including the
  format variants of current kernels and daemons. The build drops them, and the unit tests check that each sample
  finds its own record first, and that the shipped file equals the source without its samples.
- **Order:** the plugin shows pattern recommendations with an action before those without, so importing this
  catalogue together with `docs/linux-wazuh.json.gz` puts this advice first.
