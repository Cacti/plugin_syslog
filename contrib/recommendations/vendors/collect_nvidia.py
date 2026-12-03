#!/usr/bin/env python3
# +-------------------------------------------------------------------------+
# | Copyright (C) 2004-2026 The Cacti Group                                 |
# |                                                                         |
# | This program is free software; you can redistribute it and/or           |
# | modify it under the terms of the GNU General Public License             |
# | as published by the Free Software Foundation; either version 2          |
# | of the License, or (at your option) any later version.                  |
# |                                                                         |
# | This program is distributed in the hope that it will be useful,         |
# | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
# | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
# | GNU General Public License for more details.                            |
# +-------------------------------------------------------------------------+
"""Build an NVIDIA recommendation catalogue from the Cumulus Linux, Xid and Fabric Manager documentation.

Sources (docs.nvidia.com):
  - switchd Log Message Reference, Cumulus Linux 5.18:
    https://docs.nvidia.com/networking-ethernet-software/cumulus-linux-518/Monitoring-and-Troubleshooting/switchd-Log-Message-Reference/
  - FRRouting Log Message Reference, Cumulus Linux 5.18:
    https://docs.nvidia.com/networking-ethernet-software/cumulus-linux-518/Monitoring-and-Troubleshooting/FRRouting-Log-Message-Reference/
    When the published page renders without its table (as it does for 5.18 at
    the time of writing), the page's own Markdown source in NVIDIA's public docs
    repository (github.com/CumulusNetworks/docs, linked from the page's "Edit
    this page" button) is read instead.
  - Xid Errors, "Working with Xid Errors":
    https://docs.nvidia.com/deploy/xid-errors/latest/working-with-xid-errors.html
  - Fabric Manager User Guide, "NVSwitch SXid Errors":
    https://docs.nvidia.com/datacenter/tesla/fabric-manager-user-guide/index.html#nvswitch-sxid-errors
Use --cumulus-release to read another Cumulus Linux release (URL segment, e.g. 519).

Licensing: the Cumulus Linux documentation (switchd and FRR records) is
published under CC BY-NC-SA 4.0
(https://docs.nvidia.com/networking-ethernet-software/license/); the Xid and
Fabric Manager pages are under the NVIDIA Terms of Service.

Identifiers:
  - switchd: the C symbol in the message text (the function name), e.g.
    "switchd[1234]: <file>.c:<line> _range_limits_get: ..." gives _range_limits_get.
    A symbol qualifies when it contains an underscore and starts with "_" or one of
    hal_, sx_api_, rtnl_, nl_, genl_, or has at least two underscores; source file
    names (before ".c"), libc/socket names (pthread_*, recvmsg_*, SO_*) and the
    truncated vlan_range_confi are skipped. Messages sharing a symbol are merged.
  - FRR: the number of the "[EC n]" code, e.g. "bgpd[1559]: [EC 33554454] ..." gives 33554454.
  - GPU and NVSwitch: the family tokens Xid and SXid (no per-code records,
    because bare numbers would collide).

Severity: switchd CRITICAL 2, ERROR 3, WARNING 4 (merged records take the most
severe level); FRR 3 (logged through flog_err at LOG_ERR); Xid/SXid none, as the
documents state no syslog priority.

Known gaps: most switchd messages have no distinctive token and are omitted;
FRR records give the category title, not the exact log text; Onyx, UFM,
NVSM/DGX, SONiC, NVOS and BlueField are not covered; sx_api_* symbols may also
appear in other software built on the Spectrum SDK.

Usage:
  contrib/recommendations/vendors/collect_nvidia.py -o /some/dir/nvidia.json.gz
"""

import collections
import html
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import collector  # noqa: E402

CUMULUS = 'https://docs.nvidia.com/networking-ethernet-software/cumulus-linux-%s/Monitoring-and-Troubleshooting/%s/'
FRR_SOURCE = ('https://raw.githubusercontent.com/CumulusNetworks/docs/stage/content/cumulus-linux-%s/'
              'Monitoring-and-Troubleshooting/FRRouting-Log-Message-Reference.md')
XID = 'https://docs.nvidia.com/deploy/xid-errors/latest/working-with-xid-errors.html'
FABRIC = 'https://docs.nvidia.com/datacenter/tesla/fabric-manager-user-guide/index.html'

SWITCHD_LEVELS = {'CRITICAL': 2, 'ERROR': 3, 'WARNING': 4}
SWITCHD_SKIP = {'vlan_range_confi'}

FRR_DAEMONS = {'babel': 'babeld', 'bgp': 'bgpd', 'zebra': 'zebra', 'general': 'General', 'ospf': 'ospfd',
               'ospfv3': 'ospf6d', 'eigrp': 'eigrpd', 'isis': 'isisd', 'pim': 'pimd', 'rip': 'ripd',
               'ripng': 'ripngd', 'ldp': 'ldpd', 'pbr': 'pbrd', 'vrrp': 'vrrpd', 'bfd': 'bfdd',
               'static': 'staticd', 'sharp': 'sharpd', 'nhrp': 'nhrpd', 'fabricd': 'fabricd', 'pathd': 'pathd'}


def extra(parser):
    parser.add_argument('--cumulus-release', default='518',
                        help='Cumulus Linux documentation release as used in the URL (default: %(default)s)')


def text(fragment):
    fragment = re.sub(r'(?is)<(script|style|h[1-6])\b.*?</\1>', ' ', fragment)
    fragment = re.sub(r'(?i)</?(p|div|li|ul|ol|tr|td|th|table|br|pre|section|dt|dd|blockquote)\b[^>]*>', ' ', fragment)
    fragment = re.sub(r'<[^>]+>', '', fragment)

    return collector.clean(html.unescape(fragment)).replace('\u2019', "'")


def section(page, ident):
    """Return the HTML of <section id="ident">, including nested sections."""
    start = page.find('<section id="%s"' % ident)

    if start < 0:
        return ''

    depth = 0

    for tag in re.finditer(r'<(/?)section\b', page[start:]):
        depth += -1 if tag.group(1) else 1

        if depth == 0:
            end = page.find('>', start + tag.end())

            return page[start:end + 1 if end >= 0 else len(page)]

    return page[start:]


def symbols(message):
    for match in re.finditer(r'(?<![A-Za-z0-9_.])[A-Za-z0-9_]+(?![A-Za-z0-9_]|\.c\b)', message):
        token = match.group(0)

        if '_' not in token or token in SWITCHD_SKIP or re.match(r'(SO_|pthread_|recvmsg_)', token):
            continue

        if token.startswith('_') or re.match(r'(hal|sx_api|rtnl|nl|genl)_', token) or token.count('_') >= 2:
            yield token


def switchd(fetch, release):
    url = CUMULUS % (release, 'switchd-Log-Message-Reference')
    page = fetch.get(url)
    groups = collections.OrderedDict()

    for row in re.finditer(r'(?s)<tr>\s*<td>(.*?)</td>\s*<td>(.*?)</td>\s*<td>(.*?)</td>\s*<td>(.*?)</td>\s*</tr>', page):
        level, message, explanation, action = (text(x) for x in row.groups())

        for token in set(symbols(message)):
            entries = groups.setdefault(token, [])

            if not any(e[1] == message for e in entries):
                entries.append((level.upper(), message, explanation, action))

    records = []

    for token, entries in groups.items():
        levels = [SWITCHD_LEVELS[e[0]] for e in entries if e[0] in SWITCHD_LEVELS]
        severity = min(levels) if levels else collector.severity(entries[0][0])

        if len(entries) == 1:
            message, explanation, action = entries[0][1:]
        else:
            causes = list(collections.OrderedDict.fromkeys(e[2] for e in entries if e[2]))
            actions = list(collections.OrderedDict.fromkeys(e[3] for e in entries if e[3]))
            message = '%s: [details]' % token
            explanation = 'One of %d documented switchd messages containing \'%s\' (e.g. "%s"). Documented causes: %s' \
                % (len(entries), token, entries[0][1], ' / '.join(c.rstrip('.') for c in causes) + '.')
            action = ' / '.join(actions)

        records.append({'identifier': token, 'component': 'switchd', 'severity': severity, 'message': message,
                        'explanation': explanation, 'recommended_action': action, 'reference': url})

    return records


def frr_rows(fetch, release, url):
    page = fetch.get(url)
    rows = []

    for row in re.finditer(r'(?s)<tr>((?:\s*<td>.*?</td>){6})\s*</tr>', page):
        rows.append([text(c) for c in re.findall(r'(?s)<td>(.*?)</td>', row.group(1))])

    if rows:
        return rows

    source = FRR_SOURCE % release
    sys.stderr.write('nvidia: %s has no table; reading its source %s\n' % (url, source))

    for line in fetch.get(source).splitlines():
        cells = [collector.clean(c) for c in line.strip().strip('|').split('|')]

        if len(cells) == 6 and cells[2].isdigit():
            rows.append(cells)

    return rows


def frr(fetch, release):
    url = CUMULUS % (release, 'FRRouting-Log-Message-Reference')
    records = []

    for category, _level, code, title, explanation, action in frr_rows(fetch, release, url):
        if not code.isdigit():
            continue

        daemon = FRR_DAEMONS.get(category.lower(), category.lower())
        records.append({
            'identifier': code,
            'component': 'FRR %s' % daemon,
            'severity': 3,
            'message': '[EC %s] [message-text]' % code,
            'explanation': "FRR error category '%s' (%s): %s" % (title.rstrip('*').strip(), category, explanation),
            'recommended_action': action,
            'reference': url,
        })

    return records


def xid(fetch):
    page = fetch.get(XID)
    viewing = text(section(page, 'viewing-xid-messages'))
    viewing = re.sub(r'^Viewing Xid Messages #?\s*', '', viewing)
    actions = []

    for row in re.finditer(r'(?s)<tr\b[^>]*>\s*<td>(.*?)</td>\s*<td>(.*?)</td>\s*</tr>', section(page, 'analyzing-xid-errors')):
        actions.append('%s: %s' % (text(row.group(1)), text(row.group(2))))

    return [{
        'identifier': 'Xid',
        'component': 'NVRM (NVIDIA GPU driver)',
        'severity': None,
        'message': 'NVRM: Xid (PCI:[pci-bdf]): [xid-code], [xid-specific-details]',
        'explanation': viewing,
        'recommended_action': ' '.join(actions),
        'reference': XID,
    }]


def sxid(fetch):
    page = fetch.get(FABRIC)
    whole = section(page, 'nvswitch-sxid-errors')
    nonfatal = section(whole, 'non-fatal-sxid-errors')
    fatal = section(whole, 'fatal-sxid-errors')
    intro = whole.split('<section', 2)[1] if whole.count('<section') > 1 else ''
    intro = re.sub(r'^Nv[Ss]witch SXid Errors #?\s*', '', text('<section' + intro))
    nonfatal_text = re.sub(r'^Non-Fatal SXid Errors #?\s*', '', text(nonfatal))
    fatal_text = re.sub(r'^Fatal SXid Errors #?\s*', '', text(fatal))

    return [{
        'identifier': 'SXid',
        'component': 'nvidia-nvswitch (NVSwitch driver)',
        'severity': None,
        'message': 'nvidia-nvswitch[n]: SXid (PCI:[switch-pci-bdf]): [sxid-code], [Fatal|Non-fatal], [details]',
        'explanation': ' '.join(x for x in (intro, 'Non-fatal SXid errors: ' + nonfatal_text if nonfatal_text else '') if x),
        'recommended_action': ('Fatal SXid errors: ' + fatal_text) if fatal_text else '',
        'reference': FABRIC + '#nvswitch-sxid-errors',
    }]


def main():
    args = collector.arguments(__doc__.splitlines()[0], extra)
    fetch = collector.fetcher(args, 'nvidia')
    release = args.cumulus_release
    sources = [('switchd', lambda: switchd(fetch, release)), ('FRR', lambda: frr(fetch, release)),
               ('Xid', lambda: xid(fetch)), ('SXid', lambda: sxid(fetch))]

    if args.limit:
        sources = sources[:args.limit]

    records = []

    for name, collect in sources:
        try:
            found = collect()
        except Exception as e:  # keep going; one missing document should not abort the build
            sys.stderr.write('nvidia: %s: %s\n' % (name, e))
            continue

        sys.stderr.write('nvidia: %s: %d records\n' % (name, len(found)))
        records.extend(found)

    version = '%s.%s' % (release[0], release[1:]) if release.isdigit() and len(release) > 1 else release
    collector.write('nvidia', 'NVIDIA', records, args.output,
                    'NVIDIA Cumulus Linux %s switchd and FRRouting log message references, Xid errors and '
                    'Fabric Manager User Guide (docs.nvidia.com)' % version)

    return 0


if __name__ == '__main__':
    sys.exit(main())
