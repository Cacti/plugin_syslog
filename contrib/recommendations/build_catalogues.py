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
"""Build a docs/<vendor>.json.gz recommendation catalogue from extracted JSON.

The input is a syslog-recommendations JSON document extracted from the
vendor's public message reference (see docs/RECOMMENDATION_SOURCES.md). The
build drops records the importer would reject (neither an explanation nor a
recommended action), case-insensitive duplicate identifiers (first kept) and
the generic identifiers listed in EXCLUDE, then writes reproducible gzip to
the plugin's docs/ directory.

Usage: build_catalogues.py VENDOR < extracted/<vendor>.json
       VENDOR is one of: arista cisco dell fortinet hpe huawei juniper linux linux-curated linux-wazuh mikrotik
       nokia nvidia paloalto

For linux, the extracted JSON comes from extract_systemd_catalog.py; for
linux-wazuh, from extract_wazuh_rules.py. linux-curated is built from the
hand-written contrib/recommendations/linux-curated.json. cisco and juniper have no extractor;
refresh their licensing metadata without touching their records with
build_catalogues.py --metadata-only cisco (it reads docs/cisco.json.gz itself).

Each build also writes docs/<vendor>.json.gz.license with SPDX copyright and
license tags, and puts the same copyright, license, license_url and source in
the JSON document, from LICENSING below.
"""

import gzip
import io
import json
import os
import sys

# Who owns each catalogue's source material and under which terms. LicenseRef-
# identifiers name vendor terms of use; they are not open licenses (see NOTICE).
LICENSING = {
    'arista': ('Arista Networks, Inc.', 'LicenseRef-Arista-Terms-of-Use',
               'https://www.arista.com/en/terms-of-use', 'Arista EOS System Message Guide (EOS 4.15)'),
    'cisco': ('Cisco Systems, Inc. and/or its affiliates', 'LicenseRef-Cisco-Terms-of-Use',
              'https://www.cisco.com/c/en/us/about/legal/terms-conditions.html',
              'Cisco Error Message Database (CEMDB), as distributed with php-syslog-ng'),
    'dell': ('Dell Inc. or its subsidiaries', 'LicenseRef-Dell-Terms-of-Use',
             'https://www.dell.com/en-us/legal/lp/site-terms-of-use',
             'Dell PowerEdge EEMI guide, SmartFabric OS10 System Log Message Reference, OS9 configuration guide'),
    'fortinet': ('Fortinet, Inc.', 'LicenseRef-Fortinet-Terms-of-Use',
                 'https://www.fortinet.com/corporate/about-us/legal', 'FortiOS 7.6.8 Log Message Reference'),
    'hpe': ('Hewlett Packard Enterprise Development LP', 'LicenseRef-HPE-Terms-of-Use',
            'https://www.hpe.com/us/en/about/legal/terms-of-use.html',
            'HPE Comware, AOS-CX and ArubaOS-Switch log message references'),
    'huawei': ('Huawei Technologies Co., Ltd.', 'LicenseRef-Huawei-Terms-of-Use',
               'https://www.huawei.com/en/legal', 'Huawei CloudEngine and S-series Log References'),
    'juniper': ('Juniper Networks, Inc.', 'LicenseRef-Juniper-Terms-of-Use',
                'https://www.juniper.net/us/en/legal-notices.html', 'Juniper System Log Explorer'),
    'linux': ('systemd contributors', 'LGPL-2.1-or-later',
              'https://github.com/systemd/systemd/blob/v262.2/LICENSE.LGPL2.1',
              'https://github.com/systemd/systemd/blob/v262.2/catalog/systemd.catalog.in'),
    'linux-curated': ('The Cacti Group', 'GPL-2.0-or-later', 'https://github.com/Cacti/plugin_syslog/blob/develop/LICENSE',
                      'Written for the Cacti syslog plugin: contrib/recommendations/linux-curated.json'),
    'linux-wazuh': ('Wazuh, Inc.; Trend Micro, Inc. (OSSEC)', 'GPL-2.0-only',
                    'https://github.com/wazuh/wazuh/blob/v4.14.11/LICENSE',
                    'https://github.com/wazuh/wazuh/tree/v4.14.11/ruleset'),
    'mikrotik': ('SIA Mikrotikls (MikroTik)', 'LicenseRef-MikroTik-Documentation',
                 'https://help.mikrotik.com/docs/', 'MikroTik RouterOS documentation (help.mikrotik.com)'),
    'nokia': ('Nokia', 'LicenseRef-Nokia-Terms-of-Use', 'https://www.nokia.com/notices/terms/',
              'Nokia SR OS 25.10 Log Events Guide'),
    'nvidia': ('NVIDIA Corporation & affiliates', 'CC-BY-NC-SA-4.0 AND LicenseRef-NVIDIA-Terms-of-Service',
               'https://docs.nvidia.com/networking-ethernet-software/license/ (Cumulus Linux switchd and FRRouting '
               'records); https://www.nvidia.com/en-us/about-nvidia/terms-of-service/ (Xid and SXid records)',
               'NVIDIA Cumulus Linux 5.18 log message references, Xid and Fabric Manager documentation'),
    'paloalto': ('Palo Alto Networks, Inc.', 'LicenseRef-PaloAltoNetworks-Terms-of-Use',
                 'https://www.paloaltonetworks.com/legal-notices/terms-of-use',
                 'PAN-OS System Log Reference and Knowledge Base articles'),
}

# Output names are taken from this table, never from the command line.
VENDORS = {name: name for name in LICENSING}

DOCS_DIR = os.path.join(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))), 'docs')

FIELDS = ['vendor', 'identifier', 'component', 'severity', 'message',
          'explanation', 'recommended_action', 'reference']

# Pattern record fields, kept only when set.
OPTIONAL_FIELDS = ['regex', 'program']

# Identifiers that are ordinary words or protocol terms other vendors also log
# as a single token; they would show this vendor's advice for unrelated messages.
EXCLUDE = {
    'paloalto': {
        'admin-down', 'agent-event', 'auth-fail', 'auth-success', 'cache-cleared',
        'cert-expiry', 'connect-client', 'connect-fail', 'expired-time', 'fan-failure',
        'fan-inserted', 'fan-removed', 'if-add', 'if-clear', 'if-del', 'lacp-down',
        'lacp-up', 'lease-end', 'lease-start', 'link-change', 'link-down', 'load-success',
        'nego-fail', 'neighbor-down', 'nh-down', 'nh-up', 'ps-failure', 'ps-inserted',
        'relay-on', 'server-on', 'slot-up', 'speed-duplex', 'state-change', 'unresponsive',
    },
    'mikrotik': {
        '3way', 'cme', 'cmd-failed', 'conntrack', 'fcs', 'no-proposal-chosen', 'ph1', 'phase1',
    },
}


def build(vendor, source):
    records = json.load(source)['recommendations']

    seen, out, empty, excluded, duplicate = set(), [], 0, 0, 0

    for record in records:
        if not (record.get('explanation') or '').strip() and not (record.get('recommended_action') or '').strip():
            empty += 1
            continue

        key = record['identifier'].lower()

        if key in EXCLUDE.get(vendor, ()):
            excluded += 1
            continue

        if key in seen:
            duplicate += 1
            continue

        seen.add(key)
        record_out = {field: record.get(field, None if field == 'severity' else '') for field in FIELDS}
        record_out.update({field: record[field] for field in OPTIONAL_FIELDS if record.get(field)})
        out.append(record_out)

    write(vendor, out)

    print('%s: kept %d, no text %d, excluded %d, duplicate %d' % (vendor, len(out), empty, excluded, duplicate))


def write(vendor, records):
    """Write the catalogue with its licensing metadata, and its .license file."""
    copyright, license, license_url, origin = LICENSING[vendor]
    text = json.dumps({'format': 'syslog-recommendations', 'version': 1, 'copyright': copyright, 'license': license,
                       'license_url': license_url, 'source': origin, 'recommendations': records},
                      indent=2, ensure_ascii=False) + '\n'

    with open(os.path.join(DOCS_DIR, vendor + '.json.gz'), 'wb') as fh:
        # A fixed mtime and no file name keep rebuilt files byte-identical.
        with gzip.GzipFile(filename='', mode='wb', fileobj=fh, compresslevel=9, mtime=0) as gz:
            gz.write(text.encode('utf-8'))

    with open(os.path.join(DOCS_DIR, vendor + '.json.gz.license'), 'w', encoding='utf-8') as fh:
        fh.write('SPDX-FileCopyrightText: %s\nSPDX-License-Identifier: %s\n' % (copyright, license))


def main(argv):
    metadata_only = len(argv) == 3 and argv[1] == '--metadata-only'
    vendor = VENDORS.get(argv[-1]) if len(argv) == 2 or metadata_only else None

    if vendor is None:
        sys.stderr.write(__doc__)
        return 2

    if metadata_only:
        # Keep the shipped records exactly; only the licensing fields change.
        with gzip.open(os.path.join(DOCS_DIR, vendor + '.json.gz'), 'rt', encoding='utf-8') as fh:
            records = json.load(fh)['recommendations']
        write(vendor, records)
        print('%s: metadata refreshed, %d records unchanged' % (vendor, len(records)))
    else:
        build(vendor, io.TextIOWrapper(sys.stdin.buffer, encoding='utf-8'))

    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
