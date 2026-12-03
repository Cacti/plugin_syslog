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
"""Build a Palo Alto Networks recommendation catalogue from the PAN-OS System Log Reference.

Source: "Syslog Severity Reference" (System Log Reference) for current PAN-OS
(10.1 to 12.2), with one page per severity (critical, high, medium, low,
informational), each listing the SYSTEM log Event IDs and messages per log
subtype:
https://docs.paloaltonetworks.com/ngfw/administration/monitoring/use-syslog-for-monitoring/system-log-reference

The severity pages are found by following the links from the reference page,
so a renamed page (the low page is "low-severity-sytem-log-messages") is still
picked up.

Identifier: the Event ID (CSV field 9 of a SYSTEM log), for example
"tunnel-status-down" in "... SYSTEM,vpn,0,2026/11/20 17:00:01,,tunnel-status-down,...".

Severity: the page the Event ID is documented on: critical 2, high 3, medium 4,
low 5, informational 6. It is null when the Event ID is documented at more than
one severity.

Records: message is the first documented message (placeholders written as
[name]); component is the log subtype(s); explanation is generated from the
message, subtype, severity and the number of documented message variants
(distinct messages per severity page).

Excluded: generic one-word Event IDs (general, auth, api, cli, gnmi, connect,
initiate, terminate, restart, sync, N/A), Event IDs that contain spaces, Event
IDs whose messages are only placeholders (such as palo-alto-networks-message\nand syslog-conn-status), user-password-change-* Event IDs
whose documented message is not about a password change, and the 34 generic
identifiers in EXCLUDE, which would match other vendors' messages.

Known gaps: recommended_action is always empty; the reference pages give no
operator actions (the previously shipped catalogue had about a dozen
hand-written actions and explanations from Knowledge Base articles, which are
not reproduced). GlobalProtect eventid values and most HA events are not
documented in the reference.

Usage example:
  contrib/recommendations/vendors/collect_paloalto.py -o /some/dir/paloalto.json.gz
"""

import html
import os
import re
import sys
import urllib.parse
from html.parser import HTMLParser

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import collector  # noqa: E402

BASE = 'https://docs.paloaltonetworks.com'
START = BASE + '/ngfw/administration/monitoring/use-syslog-for-monitoring/system-log-reference'

SEVERITIES = ['critical', 'high', 'medium', 'low', 'informational']
LEVEL = {'critical': 2, 'high': 3, 'medium': 4, 'low': 5, 'informational': 6}

GENERIC = {'general', 'auth', 'api', 'cli', 'gnmi', 'connect', 'initiate', 'terminate', 'restart', 'sync', 'n/a'}

EXCLUDE = (
    'admin-down', 'auth-fail', 'auth-success', 'link-down', 'link-change', 'lacp-down', 'lacp-up', 'state-change',
    'neighbor-down', 'connect-fail', 'connect-client', 'nh-down', 'nh-up', 'speed-duplex', 'unresponsive',
    'fan-failure', 'fan-removed', 'fan-inserted', 'ps-failure', 'ps-inserted', 'slot-up', 'lease-start', 'lease-end',
    'cert-expiry', 'if-add', 'if-del', 'if-clear', 'relay-on', 'server-on', 'expired-time', 'load-success',
    'nego-fail', 'cache-cleared', 'agent-event',
)

PAGE_LINK = re.compile(r'href="(?:https://docs\.paloaltonetworks\.com)?(?:/content/techdocs/en_US)?'
                       r'(/ngfw/administration/monitoring/use-syslog-for-monitoring/system-log-reference/'
                       r'([a-z]+)-[a-z-]*?messages)(?:\.html)?"')


class Tables(HTMLParser):
    """Collect (subtype, event id, message) rows from the Event ID / Message tables of a page."""

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.rows = []
        self.subtype = ''
        self.heading = None
        self.cell = None
        self.cells = []

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)

        if tag == 'div' and attrs.get('class') == 'p' and attrs.get('id'):
            self.heading = []
        elif tag == 'tr':
            self.cells = []
        elif tag in ('td', 'th'):
            self.cell = []
        elif tag == 'br' and self.cell is not None:
            self.cell.append(' ')

    def handle_endtag(self, tag):
        if tag == 'div' and self.heading is not None:
            self.subtype = collector.clean(''.join(self.heading))
            self.heading = None
        elif tag in ('td', 'th') and self.cell is not None:
            self.cells.append(collector.clean(''.join(self.cell)))
            self.cell = None
        elif tag == 'tr':
            if len(self.cells) == 2 and self.cells[0] != 'Event ID':
                self.rows.append((self.subtype, self.cells[0], self.cells[1]))
            self.cells = []

    def handle_data(self, data):
        if self.cell is not None:
            self.cell.append(data)
        elif self.heading is not None:
            self.heading.append(data)


def placeholders(text):
    """Write <name> placeholders as [name] and drop the stray double quotes of the reference tables."""
    text = re.sub(r'<([^<>]*)>', lambda m: '[%s]' % '-'.join(m.group(1).split()), text)
    text = re.sub(r'%[sd]\b', '[value]', text.replace('"', ''))

    return collector.clean(re.sub(r'\[\[([^\[\]]*)\]\]', r'[\1]', text))


def only_placeholders(text):
    return not re.sub(r'<[^<>]*>|[^A-Za-z0-9]', '', text)


def excluded(identifier, message):
    if identifier.lower() in GENERIC or ' ' in identifier or only_placeholders(message):
        return True

    if identifier.lower().startswith('user-password-change') and 'password' not in message.lower():
        return True

    return False


def explanation(entry):
    subtype = '/'.join(entry['subtypes'])
    text = placeholders(entry['messages'][0]).rstrip(' !.')
    sentence = 'PAN-OS SYSTEM log event (subtype %s) reporting: %s.' % (subtype, text)

    if len(entry['severities']) == 1:
        sentence += ' Documented at %s severity.' % entry['severities'][0]
    else:
        sentence += ' Documented at several severities (%s) depending on the message.' % ', '.join(entry['severities'])

    if len(entry['messages']) > 1:
        sentence += ' %d message variants are documented.' % len(entry['messages'])

    return sentence


def main():
    args = collector.arguments(__doc__.splitlines()[0])
    fetch = collector.fetcher(args, 'paloalto')

    start = fetch.get(START)
    pages, queue, seen = {}, [start], set()

    # The reference page links only some severity pages; the others are reached through previous/next links.
    while queue:
        body = queue.pop()

        for path, word in PAGE_LINK.findall(body):
            if word in LEVEL and path not in seen:
                seen.add(path)

                if args.limit and len(pages) >= args.limit:
                    continue

                url = BASE + path
                sys.stderr.write('paloalto: %s\n' % url)
                page = fetch.get(url)
                pages[word] = (url, page)
                queue.append(page)

    entries = {}

    for word in SEVERITIES:
        if word not in pages:
            if not args.limit:
                sys.stderr.write('paloalto: warning: no %s severity page found\n' % word)
            continue

        url, page = pages[word]
        parser = Tables()
        parser.feed(page)

        for subtype, identifier, message in parser.rows:
            identifier = html.unescape(identifier).strip()

            if not identifier or excluded(identifier, message):
                continue

            entry = entries.setdefault(identifier.lower(), {
                'identifier': identifier, 'subtypes': [], 'severities': [], 'messages': [], 'variants': [],
                'reference': url})

            if subtype and subtype not in entry['subtypes']:
                entry['subtypes'].append(subtype)
            if word not in entry['severities']:
                entry['severities'].append(word)
            if (word, message) not in entry['variants']:
                entry['variants'].append((word, message))
                entry['messages'].append(message)

    records = []

    for entry in entries.values():
        entry['subtypes'].sort()
        records.append({
            'identifier': entry['identifier'],
            'component': '/'.join(entry['subtypes']),
            'severity': LEVEL[entry['severities'][0]] if len(entry['severities']) == 1 else None,
            'message': placeholders(entry['messages'][0]),
            'explanation': explanation(entry),
            'recommended_action': '',
            'reference': urllib.parse.urldefrag(entry['reference'])[0],
        })

    collector.write('paloalto', 'Palo Alto Networks', records, args.output,
                    'PAN-OS System Log Reference (Syslog Severity Reference), ' + START, exclude=EXCLUDE)

    return 0


if __name__ == '__main__':
    sys.exit(main())
