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
"""Build a Fortinet recommendation catalogue from the FortiOS Log Message Reference.

Source: "FortiOS Log Message Reference" for the FortiOS release given with
--version (default 7.6.8), one page per log message:
https://docs.fortinet.com/document/fortigate/7.6.8/fortios-log-message-reference
The type and subtype codes come from its "Log ID definitions" page
(.../656858/log-id-definitions), which also lists every message page.

Two ways to read the messages:
- default: fetch every message page (about 1,460 pages). docs.fortinet.com asks
  for a 2 second crawl delay, which is honoured, so a full run takes about an
  hour and 10 minutes and the page cache grows to about 1.3 GB.
- --pdf FILE: read the "Download PDF" version of the reference (for 7.6.8,
  FortiOS_7.6.8_Log_Reference.pdf, about 9 MB), saved with your own browser
  from the reference's "Download PDF" link. The PDF is served from Amazon S3,
  whose robots.txt cannot be read, so the collector does not download it
  itself. Only the Log ID definitions page is fetched in this mode; the run
  takes about two minutes, mostly PDF text extraction.

Identifier: the 10-digit logid with leading zeros: 2-digit log type + 2-digit
subtype (the UTM eventtype) + 6-digit message ID, as described on the "Log ID
numbers" page. In '... logid="0100032001" type="event" subtype="system" ...'
the identifier is 0100032001.

Severity: the documented level: Emergency 0, Alert 1, Critical 2, Error 3,
Warning 4, Notice 5, Information 6, Debug 7.

Records: message is the documented Message Meaning (the logdesc value);
explanation is generated from the type/subtype, logid, message ID name, meaning
and level; recommended_action is always empty because the reference documents
no operator actions.

Known gaps: the reference does not print the 10-digit IDs; they are derived
from the documented codes. Fortinet notes that the level of a log ID is not
always uniform. Bare numeric IDs can collide with other numbers in messages
from other vendors, so rely on vendor scoping.

Usage example:
  contrib/recommendations/vendors/collect_fortinet.py -o /some/dir/fortinet.json.gz
  contrib/recommendations/vendors/collect_fortinet.py --pdf ~/Downloads/FortiOS_7.6.8_Log_Reference.pdf \\
      -o /some/dir/fortinet.json.gz
"""

import html
import os
import re
import sys
import urllib.parse

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import collector  # noqa: E402

SITE = 'https://docs.fortinet.com'
PATH = '/document/fortigate/%s/fortios-log-message-reference'

FIELDS = ('Message ID', 'Message Description', 'Message Meaning', 'Type', 'Category', 'Severity')


def extra(parser):
    parser.add_argument('--version', default='7.6.8', help='FortiOS release of the reference (default: %(default)s)')
    parser.add_argument('--pdf', metavar='FILE',
                        help='read the messages from the saved "Download PDF" file of the reference instead of '
                             'fetching every message page')


def text(fragment):
    return collector.clean(html.unescape(re.sub(r'<[^>]+>', ' ', fragment)))


def definitions(page):
    """Return {type: (code, {subtype: code})} from the Log ID definitions table."""
    codes = {}
    body = page[page.find('Log Category IDs'):]
    body = body[:body.find('</table>')]

    for row in re.findall(r'<tr[^>]*>(.*?)</tr>', body, re.S):
        cells = re.findall(r'<td[^>]*>(.*?)</td>', row, re.S)

        if len(cells) != 2:
            continue

        category = re.match(r'([\w-]+):\s*(\d+)$', text(cells[0]))

        if not category:
            continue

        subtypes = {}

        for item in re.findall(r'<p[^>]*>(.*?)</p>', cells[1], re.S):
            match = re.match(r'([\w-]+):\s*(\d+)$', text(item))

            if match:
                subtypes[match.group(1).lower()] = int(match.group(2))

        codes[category.group(1).lower()] = (int(category.group(2)), subtypes)

    return codes


def html_message(page):
    values = {}

    for label, value in re.findall(r'<p[^>]*>\s*<b>\s*([^<:]+?)\s*:\s*</b>(.*?)</p>', page, re.S):
        if label in FIELDS and label not in values:
            values[label] = text(value)

    return values


def pdf_messages(path, version):
    from pypdf import PdfReader

    pages = []

    for page in PdfReader(collector.local_path(path)).pages:
        lines = (page.extract_text() or '').split('\n')

        # Drop the running header ("Log Messages") and footer ("FortiOS x Log Reference n", "Fortinet Inc.").
        if lines and lines[0].strip() == 'Log Messages':
            lines = lines[1:]
        while lines and (lines[-1].strip() == 'Fortinet Inc.' or re.match(r'FortiOS \S+ Log Reference \d+$', lines[-1].strip())
                         or not lines[-1].strip()):
            lines = lines[:-1]
        pages.append('\n'.join(lines))

    body = '\n'.join(pages)
    found = re.search(r'FortiOS (\S+) Log Reference', '\n'.join(pages[:3]))

    if found and found.group(1) != version:
        sys.stderr.write('fortinet: warning: the PDF is for FortiOS %s, not --version %s\n' % (found.group(1), version))

    pattern = (r'Message ID:\s*(\d+)\s+Message Description:\s*(.+?)\s+Message Meaning:\s*(.+?)\s+'
               r'Type:\s*(.+?)\s+Category:\s*(\S+)\s+Severity:\s*([A-Za-z]+)')

    for match in re.finditer(pattern, body, re.S):
        yield dict(zip(FIELDS, (collector.clean(value) for value in match.groups())))


def record(values, codes, reference):
    try:
        number = int(values['Message ID'])
    except (KeyError, ValueError):
        return None

    kind = values.get('Type', '').lower()
    subtype = values.get('Category', '')

    if kind not in codes or subtype.lower() not in codes[kind][1]:
        sys.stderr.write('fortinet: skipping message %d: unknown type/subtype %s/%s\n' % (number, kind, subtype))
        return None

    logid = '%02d%02d%06d' % (codes[kind][0], codes[kind][1][subtype.lower()], number)
    meaning = values.get('Message Meaning', '')
    level = values.get('Severity', '')

    if kind in ('traffic', 'event'):
        component = '%s/%s' % (kind, subtype)
        detail = 'message ID %d, %s' % (number, values.get('Message Description', ''))
    else:
        component = 'utm/%s' % kind
        detail = 'eventtype %s, message ID %d, %s' % (subtype, number, values.get('Message Description', ''))

    return {
        'identifier': logid,
        'component': component,
        'severity': collector.severity(level),
        'message': meaning,
        'explanation': 'FortiOS %s log %s (%s): %s. Documented level: %s.' % (component, logid, detail, meaning.rstrip('. '), level),
        'recommended_action': '',
        'reference': reference,
    }


def main():
    args = collector.arguments(__doc__.splitlines()[0], extra)
    fetch = collector.fetcher(args, 'fortinet')
    base = SITE + PATH % args.version
    start = base + '/656858/log-id-definitions'
    page = fetch.get(start)
    codes = definitions(page)

    if not codes:
        sys.stderr.write('fortinet: no log ID definitions found on %s\n' % start)
        return 1

    # Every page links all message pages: /<message id>/<message id>-<name>.
    links = {}

    for number, slug in re.findall(r'href="%s/(\d+)/(\1-[^"#?]+)"' % re.escape(PATH % args.version), page):
        links.setdefault(int(number), '%s/%s/%s' % (base, number, slug))

    records = []

    if args.pdf:
        for count, values in enumerate(pdf_messages(args.pdf, args.version)):
            if args.limit and count >= args.limit:
                break

            number = int(values['Message ID'])
            records.append(record(values, codes, links.get(number, '%s/%d' % (base, number))))

        source = 'FortiOS %s Log Reference (PDF %s), %s' % (args.version, os.path.basename(args.pdf), base)
    else:
        for count, number in enumerate(sorted(links)):
            if args.limit and count >= args.limit:
                break

            url = links[number]

            if count % 100 == 0:
                sys.stderr.write('fortinet: %d/%d %s\n' % (count, len(links), url))

            records.append(record(html_message(fetch.get(url)), codes, urllib.parse.urldefrag(url)[0]))

        source = 'FortiOS %s Log Message Reference, %s' % (args.version, base)

    records = sorted((r for r in records if r), key=lambda r: r['identifier'])
    collector.write('fortinet', 'Fortinet', records, args.output, source)

    return 0


if __name__ == '__main__':
    sys.exit(main())
