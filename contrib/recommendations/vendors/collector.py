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
"""Shared helpers for the vendor recommendation collectors.

The collectors build a recommendation catalogue from a vendor's public
documentation on the site that runs them, for that site's own use. The plugin
does not ship these catalogues, because the vendors' documentation is not
licensed for redistribution; see docs/VENDOR_COLLECTORS.md.

Every page is fetched at most once (pages are cached on disk), robots.txt is
honoured, and requests are spaced by --delay seconds.
"""

import argparse
import gzip
import hashlib
import json
import os
import sys
import tempfile
import time
import urllib.error
import urllib.parse
import urllib.request
import urllib.robotparser

USER_AGENT = 'Cacti-Syslog-Recommendation-Collector/1.0 (+https://github.com/Cacti/plugin_syslog; site-internal use)'

FIELDS = ['vendor', 'identifier', 'component', 'severity', 'message', 'explanation', 'recommended_action', 'reference']

# Who owns each vendor's documentation and the terms it is published under.
# The collected catalogue carries these so its origin stays visible.
LICENSING = {
    'arista': ('Arista Networks, Inc.', 'LicenseRef-Arista-Terms-of-Use', 'https://www.arista.com/en/terms-of-use'),
    'cisco': ('Cisco Systems, Inc. and/or its affiliates', 'LicenseRef-Cisco-Terms-of-Use',
              'https://www.cisco.com/c/en/us/about/legal/terms-conditions.html'),
    'dell': ('Dell Inc. or its subsidiaries', 'LicenseRef-Dell-Terms-of-Use',
             'https://www.dell.com/en-us/legal/lp/site-terms-of-use'),
    'fortinet': ('Fortinet, Inc.', 'LicenseRef-Fortinet-Terms-of-Use', 'https://www.fortinet.com/corporate/about-us/legal'),
    'hpe': ('Hewlett Packard Enterprise Development LP', 'LicenseRef-HPE-Terms-of-Use',
            'https://www.hpe.com/us/en/about/legal/terms-of-use.html'),
    'huawei': ('Huawei Technologies Co., Ltd.', 'LicenseRef-Huawei-Terms-of-Use', 'https://www.huawei.com/en/legal'),
    'juniper': ('Juniper Networks, Inc.', 'LicenseRef-Juniper-Terms-of-Use', 'https://www.juniper.net/us/en/legal-notices.html'),
    'nokia': ('Nokia', 'LicenseRef-Nokia-Terms-of-Use', 'https://www.nokia.com/notices/terms/'),
    'nvidia': ('NVIDIA Corporation & affiliates', 'CC-BY-NC-SA-4.0 AND LicenseRef-NVIDIA-Terms-of-Service',
               'https://docs.nvidia.com/networking-ethernet-software/license/'),
    'paloalto': ('Palo Alto Networks, Inc.', 'LicenseRef-PaloAltoNetworks-Terms-of-Use',
                 'https://www.paloaltonetworks.com/legal-notices/terms-of-use'),
}

# The documentation hosts each collector may download from, over HTTPS only.
HOSTS = {
    'cisco': ('raw.githubusercontent.com',),
    'dell': ('dl.dell.com', 'www.dell.com'),
    'fortinet': ('docs.fortinet.com',),
    'hpe': ('support.hpe.com',),
    'huawei': ('support.huawei.com',),
    'juniper': ('apps.juniper.net',),
    'nokia': ('documentation.nokia.com',),
    'nvidia': ('docs.nvidia.com', 'raw.githubusercontent.com'),
    'paloalto': ('docs.paloaltonetworks.com',),
}

NOTICE = ('This catalogue was built from %s documentation for use within your organisation. '
          'It remains subject to the vendor\'s terms (%s); do not redistribute it.')


def local_path(path):
    """Resolve a file or directory named on the command line.

    Only paths inside the user's home directory, the working directory or the
    system temporary directory are accepted, so a mistyped or crafted argument
    cannot read or overwrite files elsewhere.
    """
    resolved = os.path.realpath(os.path.expanduser(path))
    roots = [os.path.realpath(os.path.expanduser('~')), os.path.realpath(os.getcwd()),
             os.path.realpath(tempfile.gettempdir())]

    for root in roots:
        if resolved == root or resolved.startswith(root.rstrip(os.sep) + os.sep):
            return resolved

    raise SystemExit('error: %s is outside your home, working and temporary directories' % path)


class Fetcher:
    """Polite, cached HTTP access to a vendor's documentation."""

    def __init__(self, cache_dir, delay, hosts=(), user_agent=USER_AGENT):
        self.cache_dir = local_path(cache_dir)
        self.hosts = frozenset(hosts)
        self.delay = delay
        self.user_agent = user_agent
        self.last = 0.0
        self.robots = {}
        os.makedirs(self.cache_dir, exist_ok=True)

    def _robots(self, url):
        parts = urllib.parse.urlsplit(url)
        root = '%s://%s' % (parts.scheme, parts.netloc)

        if root not in self.robots:
            parser = urllib.robotparser.RobotFileParser(root + '/robots.txt')

            try:
                parser.read()
            except (urllib.error.URLError, OSError):
                # An unreadable robots.txt is not permission to crawl.
                parser = None
            self.robots[root] = parser

        return self.robots[root]

    def allowed(self, url):
        parser = self._robots(url)

        return parser is not None and parser.can_fetch(self.user_agent, url)

    def wait_for(self, url):
        """Seconds to wait between requests to url's site: --delay, or the site's Crawl-delay if longer."""
        parser = self._robots(url)
        crawl = parser.crawl_delay(self.user_agent) if parser else None

        return max(self.delay, float(crawl or 0))

    def get(self, url, binary=False, headers=None, data=None):
        """Return the body of url (str, or bytes when binary), from the cache when possible.

        data, when given, is sent as a POST body and is part of the cache key. Only
        HTTPS URLs on the vendor's documentation hosts are fetched.
        """
        parts = urllib.parse.urlsplit(url)

        if parts.scheme != 'https' or parts.hostname not in self.hosts:
            raise PermissionError('refusing to fetch %s: only https on %s' % (url, ', '.join(sorted(self.hosts)) or 'no host'))

        key = hashlib.sha256((url + '\0' + (data.decode('utf-8', 'replace') if data else '')).encode('utf-8')).hexdigest()
        path = os.path.join(self.cache_dir, key)

        if os.path.exists(path):
            with open(path, 'rb') as fh:
                body = fh.read()
        else:
            if self._robots(url) is None:
                raise PermissionError('robots.txt for %s could not be read; not fetching %s' % (parts.hostname, url))

            if not self.allowed(url):
                raise PermissionError('robots.txt disallows %s' % url)

            wait = self.wait_for(url) - (time.time() - self.last)

            if wait > 0:
                time.sleep(wait)

            request = urllib.request.Request(url, data=data, headers=dict({'User-Agent': self.user_agent}, **(headers or {})))
            body = None

            for attempt in range(3):
                try:
                    with urllib.request.urlopen(request, timeout=60) as response:
                        body = response.read()
                    break
                except urllib.error.HTTPError as e:
                    if e.code in (401, 403, 404, 410):
                        raise
                    time.sleep(max(self.wait_for(url), 5 * (attempt + 1)))
                except (urllib.error.URLError, OSError):
                    time.sleep(max(self.wait_for(url), 5 * (attempt + 1)))
            self.last = time.time()

            if body is None:
                raise IOError('could not fetch %s' % url)

            with open(path + '.tmp', 'wb') as fh:
                fh.write(body)
            os.replace(path + '.tmp', path)

        return body if binary else body.decode('utf-8', errors='replace')


def arguments(description, extra=None):
    """Parse the common collector options; extra(parser) may add vendor options."""
    parser = argparse.ArgumentParser(description=description)
    parser.add_argument('-o', '--output', required=True,
                        help='catalogue to write: a .json or .json.gz file, kept outside the plugin directory')
    parser.add_argument('--cache', default=os.path.join(os.path.expanduser('~'), '.cache', 'cacti-syslog-collectors'),
                        help='page cache directory (default: %(default)s)')
    parser.add_argument('--delay', type=float, default=1.5, help='seconds between requests (default: %(default)s)')
    parser.add_argument('--limit', type=int, default=0, help='stop after this many source pages or documents, for testing')

    if extra:
        extra(parser)

    return parser.parse_args()


def fetcher(args, vendor):
    return Fetcher(os.path.join(args.cache, vendor), args.delay, HOSTS.get(vendor, ()))


def clean(text):
    return ' '.join((text or '').split())


def severity(value):
    """Map a documented severity word or number to the syslog 0-7 scale, or None."""
    if value is None:
        return None

    text = str(value).strip().lower()

    if text.isdigit() and 0 <= int(text) <= 7:
        return int(text)

    words = {'emergency': 0, 'emergencies': 0, 'emerg': 0, 'alert': 1, 'alerts': 1, 'critical': 2, 'crit': 2,
             'error': 3, 'errors': 3, 'err': 3, 'warning': 4, 'warnings': 4, 'warn': 4, 'notice': 5,
             'notifications': 5, 'notification': 5, 'informational': 6, 'information': 6, 'info': 6, 'debug': 7,
             'debugging': 7}

    return words.get(text)


def write(vendor_key, vendor_name, records, output, source, exclude=()):
    """Normalise, de-duplicate and write records as a syslog-recommendations document."""
    exclude = {x.lower() for x in exclude}
    seen, out, dropped = set(), [], 0

    for record in records:
        identifier = clean(record.get('identifier')).rstrip(':')
        explanation = (record.get('explanation') or '').strip()
        action = (record.get('recommended_action') or '').strip()

        if not identifier or ' ' in identifier or not (explanation or action) or identifier.lower() in exclude \
                or identifier.lower() in seen:
            dropped += 1
            continue

        seen.add(identifier.lower())
        row = {field: record.get(field, None if field == 'severity' else '') for field in FIELDS}
        row.update({'vendor': vendor_name, 'identifier': identifier, 'explanation': explanation, 'recommended_action': action})

        for field in ('component', 'message', 'reference'):
            row[field] = (row[field] or '').strip()
        out.append(row)

    if not out:
        raise SystemExit('%s: no records collected (%d dropped); %s left unchanged' % (vendor_key, dropped, output))

    copyright, license, license_url = LICENSING[vendor_key]
    document = {
        'format': 'syslog-recommendations', 'version': 1,
        'copyright': copyright, 'license': license, 'license_url': license_url, 'source': source,
        'notice': NOTICE % (vendor_name, license_url),
        'recommendations': out,
    }
    text = json.dumps(document, indent=2, ensure_ascii=False) + '\n'

    output = local_path(output)
    plugin = os.path.dirname(os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__)))))

    if os.path.abspath(output).startswith(plugin + os.sep):
        sys.stderr.write('warning: writing inside the plugin directory; do not commit or redistribute %s\n' % output)

    if output.endswith('.gz'):
        with open(output, 'wb') as fh, gzip.GzipFile(filename='', mode='wb', fileobj=fh, compresslevel=9, mtime=0) as gz:
            gz.write(text.encode('utf-8'))
    else:
        with open(output, 'w', encoding='utf-8') as fh:
            fh.write(text)

    sys.stderr.write('%s: wrote %d records to %s (%d dropped: empty, excluded or duplicate)\n'
                     % (vendor_key, len(out), output, dropped))
    sys.stderr.write(document['notice'] + '\n')

    return len(out)
