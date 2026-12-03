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
"""Build a Nokia SR OS recommendation catalogue from the SR OS Log Events Guide.

Source: Nokia SR OS Log Events Guide (HTML, one page per application), release
25.10 by default:
  https://documentation.nokia.com/sr/25-10/7750-sr/titles/log-events.html
The title page links to one page per application (log-<app>.html); every event
on those pages is a properties table (Application name, Event ID, Event name,
Default severity, Message format string, Cause, Effect, Recovery). Use
--release to read another release, e.g. --release 24-10 (the URL path segment).

Identifier: APPLICATION-SEVERITY-EventName-EventID with the default severity in
upper case, as it appears in SR OS syslog lines, e.g.
  <188>Jan  2 18:43:23 10.221.38.108 TMNX: 17 Base SYSTEM-WARNING-tmnxStateChange-2009 [CHASSIS]: ...
gives SYSTEM-WARNING-tmnxStateChange-2009.

Severity (from the default severity): critical 2, major 3, minor 4, warning 4,
cleared 6, indeterminate 6. Nokia's own syslog PRI mapping differs (critical 1,
major 2, minor 3).

Explanation is the documented Cause plus Effect; the recommended action is the
documented Recovery. "N/A" values are ignored, so events whose Cause, Effect and
Recovery are all "N/A" are omitted. References point to the application page
plus the event anchor.

Known gaps: 7210 SAS and SR Linux are not covered (SR Linux lines carry no
stable event token). If an operator changes an event's severity with
"log event-control" the token changes and will not match. The CLEARED,
INDETERMINATE and CRITICAL words in tokens are assumed by analogy.

Usage:
  contrib/recommendations/vendors/collect_nokia.py -o /some/dir/nokia.json.gz
  contrib/recommendations/vendors/collect_nokia.py --release 25-10 --limit 3 -o /some/dir/nokia.json.gz
"""

import html
import os
import re
import sys
import urllib.parse

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import collector  # noqa: E402

TITLE = 'https://documentation.nokia.com/sr/%s/7750-sr/titles/log-events.html'

SEVERITY = {'critical': 2, 'major': 3, 'minor': 4, 'warning': 4, 'cleared': 6, 'indeterminate': 6}


def extra(parser):
    parser.add_argument('--release', default='25-10',
                        help='SR OS documentation release as used in the URL (default: %(default)s)')


def text(fragment):
    fragment = re.sub(r'(?is)<(script|style)\b.*?</\1>', ' ', fragment)
    fragment = re.sub(r'(?i)</?(p|div|li|ul|ol|tr|td|th|table|br|pre|section|dt|dd|blockquote|h[1-6])\b[^>]*>', ' ', fragment)
    fragment = re.sub(r'<[^>]+>', '', fragment)

    return collector.clean(html.unescape(fragment))


def present(value):
    return '' if value.strip().rstrip('.').upper() in ('', 'N/A', 'NA', 'NONE') else value


def parse_page(page, url):
    records = []

    for match in re.finditer(r'(?s)<article\b[^>]*\bid="(evnt[^"]*)"[^>]*>(.*?)</article>', page):
        anchor, body = match.groups()
        props = {}

        for row in re.finditer(r'(?s)<tr\b[^>]*>\s*<td\b[^>]*>(.*?)</td>\s*<td\b[^>]*>(.*?)</td>\s*</tr>', body):
            props[text(row.group(1)).lower()] = row.group(2)

        app = text(props.get('application name', ''))
        event_id = text(props.get('event id', ''))
        name = text(props.get('event name', ''))
        level = text(props.get('default severity', '')).lower()

        if not (app and event_id and name and level):
            continue

        message = re.sub(r'\$([A-Za-z0-9_.]+)\$', r'[\1]', text(props.get('message format string', '')))
        cause = present(text(props.get('cause', '')))
        effect = present(text(props.get('effect', '')))
        recovery = present(text(props.get('recovery', '')))
        explanation = ' '.join(x for x in (cause, ('Effect: ' + effect) if effect else '') if x)

        records.append({
            'identifier': '%s-%s-%s-%s' % (app.upper(), level.upper(), name, event_id),
            'component': app.upper(),
            'severity': SEVERITY.get(level, collector.severity(level)),
            'message': message,
            'explanation': explanation,
            'recommended_action': recovery,
            'reference': url + '#' + anchor,
        })

    return records


def main():
    args = collector.arguments(__doc__.splitlines()[0], extra)
    fetch = collector.fetcher(args, 'nokia')
    title = TITLE % args.release
    index = fetch.get(title)

    pages = []

    for href in re.findall(r'href="([^"#?]*/log-events/log-[^"#?]+\.html)"', index):
        url = urllib.parse.urljoin(title, href)

        if not url.endswith('/log-events-overview.html') and url not in pages:
            pages.append(url)

    if not pages:
        sys.stderr.write('nokia: no application pages found on %s\n' % title)
        return 1

    if args.limit:
        pages = pages[:args.limit]

    records = []

    for number, url in enumerate(pages, 1):
        try:
            found = parse_page(fetch.get(url), url)
        except Exception as e:  # keep going; one missing application should not abort the build
            sys.stderr.write('nokia: %s: %s\n' % (url, e))
            continue

        sys.stderr.write('nokia: [%d/%d] %s: %d events\n' % (number, len(pages), url.rsplit('/', 1)[-1], len(found)))
        records.extend(found)

    release = args.release.replace('-', '.')
    collector.write('nokia', 'Nokia', records, args.output, 'Nokia SR OS %s Log Events Guide (%s)' % (release, title))

    return 0


if __name__ == '__main__':
    sys.exit(main())
