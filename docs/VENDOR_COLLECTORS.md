# Building vendor recommendation catalogues

The Syslog plugin ships only openly licensed recommendation catalogues (see
[Recommendation sources and licensing](../README.md#recommendation-sources-and-licensing)).
Network vendors publish their system log message references under terms that
allow reading and internal use but not redistribution, so the plugin cannot
include catalogues built from them.

The scripts in [contrib/recommendations/vendors/](../contrib/recommendations/vendors/)
let each site build these catalogues itself, from the vendor's own published
documentation, and import them on its own Recommendations page. The scripts are
part of the plugin and licensed GPL-2.0-or-later; **the catalogues they produce
are not**. A catalogue you build is a copy of the vendor's text and stays under
the vendor's terms:

- Use it within your own organisation.
- Do not redistribute it, commit it to a repository, attach it to issues or
  publish it.
- Keep it outside the plugin directory, so it is not copied with the plugin.
  The scripts warn if the output path is inside the plugin.

Every catalogue a script writes records its source, the vendor's copyright and
license reference, and that notice in its `copyright`, `license`,
`license_url`, `source` and `notice` fields. The plugin's importer ignores those
fields.

This page describes how to run the scripts and is not legal advice. Check the
vendor's current terms of use before you build or use a catalogue.

## Requirements

- Python 3.9 or later.
- `pypdf` and `pdfminer.six` for the scripts that read PDF documents (Arista,
  Dell, Fortinet `--pdf`, HPE and Huawei):
  `pip install --user pypdf pdfminer.six`.
- Internet access for the scripts that download documentation, or the vendor
  documents saved with a browser for those that cannot.

The scripts do not need Cacti or the plugin and can run on any machine; copy
the output to a workstation and import it from the browser.

## Common options

All scripts share these options:

| Option | Meaning |
|--------|---------|
| `-o FILE`, `--output FILE` | Catalogue to write (required). A name ending in `.gz` is compressed. Keep it outside the plugin directory. |
| `--cache DIR` | Where downloaded pages are kept (default `~/.cache/cacti-syslog-collectors`). An interrupted run resumes from the cache, and later runs are fast. |
| `--delay SECONDS` | Pause between requests (default 1.5). A site's own `Crawl-delay` is honoured if it is longer. |
| `--limit N` | Stop after N pages or documents; useful for a quick test. |

Files and directories named on the command line (the output, the cache, and a
script's `--pdf`, `--file` or `--from`) must be inside your home directory, the
working directory or the system temporary directory; anything else is refused.
Downloads are made over HTTPS from the vendor's own documentation hosts only.

The scripts identify themselves with their own User-Agent, obey each site's
`robots.txt` (a site whose `robots.txt` cannot be read is not fetched from),
space retries by at least the request delay, and never try to get around a
block, login or paywall. A run that collects no records exits with an error and
leaves an existing output file unchanged. When a
site does not allow scripted downloads, the script says so and asks for files
you saved with a browser.

## Vendors

| Vendor | Script | Source | How the documents are obtained | Approximate result |
|--------|--------|--------|--------------------------------|--------------------|
| Arista | `collect_arista.py` | EOS System Message Guide (PDF) | You download the guide from Arista's support portal (login required) and pass it with `--pdf` | About 1,050 records from the 4.15 guide |
| Cisco | `collect_cisco.py` | Cisco Error Message Database (CEMDB) dump in the php-syslog-ng project | Downloaded from GitHub, pinned to a commit; `--file` reads another copy | About 27,300 records |
| Dell | `collect_dell.py` | PowerEdge Error and Event Messages Reference (EEMI) and SmartFabric OS10 System Log Message Reference (PDFs) | You download both PDFs with a browser (Dell does not allow scripted downloads) | About 7,100 records, about 4.5 minutes for the first run |
| Fortinet | `collect_fortinet.py` | FortiOS Log Message Reference (`--version`, default 7.6.8) | Fetched page by page from docs.fortinet.com, or read from the reference's PDF with `--pdf` | About 1,460 records; about 70 minutes page by page, 1 minute from the PDF |
| HPE | `collect_hpe.py` | Comware 7, Comware 5, AOS-CX and ArubaOS-Switch log message references | Fetched from the HPE Support Center; `--from DIR` reads saved copies | About 4,900 records, about 6 minutes |
| Huawei | `collect_huawei.py` | CloudEngine and S-series Log References | You save the documents with a browser (Huawei does not allow scripted downloads) and pass `--from DIR` | Depends on the documents saved |
| Juniper | `collect_juniper.py` | Juniper System Log Explorer (Junos OS and Junos OS Evolved) | Fetched from the explorer's public data | About 6,900 records, about 3 hours |
| Nokia | `collect_nokia.py` | SR OS Log Events Guide (`--release`, default 25-10) | Fetched from documentation.nokia.com | About 2,000 records, about 3 minutes |
| NVIDIA | `collect_nvidia.py` | Cumulus Linux switchd and FRRouting log message references, Xid errors, Fabric Manager SXid errors | Fetched from docs.nvidia.com and NVIDIA's public Cumulus documentation repository | About 260 records, seconds |
| Palo Alto Networks | `collect_paloalto.py` | PAN-OS System Log Reference | Fetched from docs.paloaltonetworks.com | About 360 records, seconds |

Counts and times depend on the document versions and your connection. Each
script's header describes its sources, identifier form, severity mapping and
any records it leaves out; run a script with `--help` for its options.

### Arista

```sh
python3 contrib/recommendations/vendors/collect_arista.py \
  --pdf ~/Downloads/EOS-System-Message-Guide.pdf -o ~/catalogues/arista.json.gz
```

Sign in to Arista's support portal and download the EOS System Message Guide.
`--pdf` may be repeated to combine guides for several releases; a message found
in an earlier file wins. `--reference URL` records where you obtained the guide.
The script downloads nothing.

### Cisco

```sh
python3 contrib/recommendations/vendors/collect_cisco.py -o ~/catalogues/cisco.json.gz
```

Downloads `html/install/sql/cemdb.sql.gz` from the
[daedalus/php-syslog-ng](https://github.com/daedalus/php-syslog-ng) repository
at a pinned commit, the same source as earlier releases of this catalogue. The
repository's license covers the php-syslog-ng code; the message texts remain
Cisco's. Use `--file` for a local copy of the dump, such as one downloaded from another mirror.

### Dell

```sh
python3 contrib/recommendations/vendors/collect_dell.py -o ~/catalogues/dell.json.gz \
  --pdf ~/Downloads/poweredge-eemi.pdf --os10-pdf ~/Downloads/os10-syslog-reference.pdf
```

Download with a browser:

- [PowerEdge Servers Error and Event Messages Reference Guide](https://dl.dell.com/content/manual64973867-poweredge-servers-error-and-event-messages-reference-guide.pdf)
- [Dell SmartFabric OS10 System Log Message Reference](https://dl.dell.com/content/manual23434279-dell-smartfabric-os10-system-log-message-reference.pdf)

Alternatively put the PDFs, or OS10 topic pages saved with "Save Page As", in a
directory and pass `--from DIR`. Only EEMI messages that iDRAC can send to a
remote syslog server are kept. OS9 messages are not collected.

### Fortinet

```sh
python3 contrib/recommendations/vendors/collect_fortinet.py -o ~/catalogues/fortinet.json.gz \
  --pdf ~/Downloads/FortiOS_7.6.8_Log_Reference.pdf
```

Without `--pdf` the script fetches every message page of the reference, which
takes over an hour because docs.fortinet.com asks for two seconds between
requests. The PDF, saved from the reference's "Download PDF" link, gives the
same records in about a minute. The identifier is the 10-digit `logid`.

### HPE

```sh
python3 contrib/recommendations/vendors/collect_hpe.py -o ~/catalogues/hpe.json.gz
```

`--doc` selects documents (`c7-5900`, `c7-12900`, `c5-5500`, `aoscx`, `aoss`, or
their docIds). If the HPE Support Center refuses scripted access, save the
documents with a browser as `<docId>.pdf` (or the AOS-CX pages as
`<docId>.html` or `<docId>/*.html`) and pass `--from DIR`.

### Huawei

```sh
python3 contrib/recommendations/vendors/collect_huawei.py --from ~/huawei-docs \
  -o ~/catalogues/huawei.json.gz
```

Huawei's `robots.txt` does not allow scripts, so save these Log References with
a browser, each in a subdirectory named after its document ID:

- `EDOC1100459363`: [CloudEngine S16700 Log Reference](https://support.huawei.com/enterprise/en/doc/EDOC1100459363)
- `EDOC1100613732`: [CloudEngine 9800, 8800, and 6800 Log Reference](https://support.huawei.com/enterprise/en/doc/EDOC1100613732)
- `EDOC1000178180`: [S1720, S2700, S5700, and S6720 Log Reference](https://support.huawei.com/enterprise/en/doc/EDOC1000178180)

Use the document's Download button (a `.zip`, an unpacked `.chm` or a `.pdf`),
or "Save Page As" on each log topic. The script header has the details. This
parser has been tested only on sample pages, not on a complete download; please
report any document it fails to read.

### Juniper

```sh
python3 contrib/recommendations/vendors/collect_juniper.py -o ~/catalogues/juniper.json.gz
```

By default the script collects the newest and oldest release of Junos OS and
Junos OS Evolved listed by the Juniper System Log Explorer: about 6,900
messages, each needing one request, so a full run takes about three hours at
the default delay. Narrow it with `--product junos` or `--release 24.4R2`, and
rerun after an interruption to continue from the cache.

### Nokia

```sh
python3 contrib/recommendations/vendors/collect_nokia.py -o ~/catalogues/nokia.json.gz
```

The identifier is `APPLICATION-SEVERITY-EventName-EventID`, with the event's
default severity. Use `--release` (for example `24-10`) for another SR OS
documentation release.

### NVIDIA

```sh
python3 contrib/recommendations/vendors/collect_nvidia.py -o ~/catalogues/nvidia.json.gz
```

The Cumulus Linux documentation is licensed CC BY-NC-SA 4.0 (non-commercial,
share-alike); the Xid and Fabric Manager pages are under NVIDIA's terms of
service. Use `--cumulus-release` (for example `517`) for another Cumulus Linux
release.

### Palo Alto Networks

```sh
python3 contrib/recommendations/vendors/collect_paloalto.py -o ~/catalogues/paloalto.json.gz
```

Generic event IDs such as `auth-fail` and `link-down`, which other vendors'
messages also contain, are left out. Records have no recommended action.

## Importing a catalogue

1. Copy the catalogue to the machine you browse from.
2. In Cacti, open Console > Syslog Settings > Recommendations.
3. Choose Import and select the file. Both `.json` and `.json.gz` are accepted.

Records are keyed by vendor and identifier, so importing a newer build replaces
the matching records. To remove a vendor's records, filter the Recommendations
page by that vendor and use the Delete action.
