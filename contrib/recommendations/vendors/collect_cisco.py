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
"""Build a Cisco recommendation catalogue from the Cisco Error Message Database (CEMDB) dump.

Source: the CEMDB table that php-syslog-ng (the predecessor of LogZilla) shipped for
its "Cisco Error Message" lookup, as kept in the php-syslog-ng repository on GitHub:

  https://github.com/daedalus/php-syslog-ng  (repository licence shown: GPL-2.0)
  file html/install/sql/cemdb.sql.gz, commit b9dc7ea3ed655abdfe21cbedafa3709b3039e944
  (30,968 INSERT rows, collected by php-syslog-ng from Cisco's message guides in 2007)

The same table is also in https://github.com/OpenAai/php-syslog-ng as the uncompressed
www/html/install/sql/cemdb.sql (byte-identical once decompressed); download it and pass
the local copy (.sql or .sql.gz) with --file. The message texts themselves are
Cisco's documentation and remain subject to Cisco's terms whatever the repository licence.

Each row is (id, name, message, explanation, action, datetime). The name, for example
"%LINK-3-UPDOWN:", becomes the identifier without the trailing colon (and without any text that
follows that colon), exactly as it appears in syslog: "%LINK-3-UPDOWN". The component is the facility
(LINK, or ROUTING-CLNS for "%ROUTING-CLNS-3-...") and the severity is the number in the identifier
(0-7); names without a numeric severity (for example "%PIX-n-106100") get neither. HTML in the texts
is reduced to plain text: "<br>" becomes a space, while paragraphs and list items keep their own
lines. Where the table has several rows for one identifier (the same text with and without line
breaks, or different platforms' wording) the row with the longest explanation and action is kept.

Known gaps: the data dates from 2007 (IOS 12.x, CatOS, PIX/ASA 7.x, MDS SAN-OS), so newer
messages are missing and some may have changed. Records carry no reference URL. Identifiers are
kept as published, so about 860 of them (e.g. "%PIX|ASA-...", "%FCDD-SLOT#-...") cannot be matched
by the plugin's lookup tokenizer, and identifiers that differ only in case are merged.
--limit stops after that many table rows.

Usage:
  contrib/recommendations/vendors/collect_cisco.py -o /some/dir/cisco.json.gz
  contrib/recommendations/vendors/collect_cisco.py -o /some/dir/cisco.json.gz --file cemdb.sql.gz
"""

import gzip
import html
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import collector  # noqa: E402

REPOSITORY = 'https://github.com/daedalus/php-syslog-ng'
COMMIT = 'b9dc7ea3ed655abdfe21cbedafa3709b3039e944'
PATH = 'html/install/sql/cemdb.sql.gz'
URL = 'https://raw.githubusercontent.com/daedalus/php-syslog-ng/%s/%s' % (COMMIT, PATH)

INSERT = re.compile(r"^\s*INSERT\s+(?:IGNORE\s+)?INTO\s+`?cemdb`?\s+VALUES\s*\(", re.I)
NAME = re.compile(r'^%(.+?)-([0-7])-([A-Za-z0-9_-]+)$')
CUT = re.compile(r'^(%.+?-[0-7]-[^:\s]+):')
BREAK = re.compile(r'<br\s*/?>', re.I)
PARAGRAPH_BREAK = re.compile(r'(?:<br\s*/?>\s*){2,}', re.I)
LIST_BREAK = re.compile(r'<br\s*/?>\s*(?=(?:-|\d+[.)])\s)', re.I)
PARAGRAPH = re.compile(r'</(?:p|div|ul|ol)\s*>', re.I)
ITEM = re.compile(r'<li\b[^>]*>', re.I)
# Only real HTML tags are removed: message texts also use <slot>-style placeholders.
TAG = re.compile(r'</?(?:a|b|i|u|em|strong|font|span|p|div|ul|ol|li|sup|sub|tt|code|pre|center)\b[^>]*>', re.I)
ESCAPES = {'0': '\0', 'b': '\b', 'n': '\n', 'r': '\r', 't': '\t', 'Z': '\x1a'}


def extra(parser):
    parser.add_argument('--file', help='read a local copy of the CEMDB SQL dump (.sql or .sql.gz) instead of downloading')


def values(line):
    """Return the fields of one "INSERT ... VALUES (...);" row, or None if the line is not one."""
    match = INSERT.match(line)

    if not match:
        return None

    fields, i, n = [], match.end(), len(line)

    while i < n:
        while i < n and line[i] in ' \t,':
            i += 1

        if i >= n or line[i] == ')':
            break

        if line[i] == "'":
            i += 1
            text = []

            while i < n:
                c = line[i]

                if c == '\\' and i + 1 < n:
                    text.append(ESCAPES.get(line[i + 1], line[i + 1]))
                    i += 2
                elif c == "'" and i + 1 < n and line[i + 1] == "'":
                    text.append("'")
                    i += 2
                elif c == "'":
                    i += 1
                    break
                else:
                    text.append(c)
                    i += 1
            fields.append(''.join(text))
        else:
            start = i

            while i < n and line[i] not in ',)':
                i += 1
            fields.append(line[start:i].strip())

    return fields


def text(value):
    """Turn a CEMDB field into plain text, keeping list items and paragraphs on their own lines."""
    value = PARAGRAPH_BREAK.sub('\n\n', value or '')
    value = LIST_BREAK.sub('\n', value)
    value = BREAK.sub(' ', value)
    value = PARAGRAPH.sub('\n', value)
    value = ITEM.sub('\0', value)
    value = html.unescape(TAG.sub('', value))
    lines = [' '.join(line.split()) for line in value.split('\n')]
    value = re.sub(r'\s*\0\s*', '\n- ', '\n'.join(lines))

    return re.sub(r'\n{3,}', '\n\n', value).strip()


def main():
    args = collector.arguments(__doc__.splitlines()[0], extra)

    if args.file:
        with open(collector.local_path(args.file), 'rb') as fh:
            data = fh.read()
        reference = os.path.basename(args.file)
    else:
        data = collector.fetcher(args, 'cisco').get(URL, binary=True)
        reference = URL

    if data[:2] == b'\x1f\x8b':
        data = gzip.decompress(data)

    rows, best = 0, {}

    for line in data.decode('utf-8', errors='replace').splitlines():
        fields = values(line)

        if not fields or len(fields) < 5:
            continue

        rows += 1
        name = collector.clean(fields[1])
        cut = CUT.match(name)
        identifier = cut.group(1) if cut else name.rstrip(':')
        match = NAME.match(identifier)
        record = {
            'identifier': identifier,
            'component': match.group(1) if match else '',
            'severity': int(match.group(2)) if match else None,
            'message': text(fields[2]),
            'explanation': text(fields[3]),
            'recommended_action': text(fields[4]),
            'reference': '',
        }
        size = len(record['explanation']) + len(record['recommended_action'])
        key = identifier.lower()

        # Keep the fullest of the rows for one identifier (the first of equally long ones).
        if key not in best or size > best[key][0]:
            best[key] = (size, record)

        if args.limit and rows >= args.limit:
            break

    records = [record for size, record in best.values()]

    sys.stderr.write('cisco: %d CEMDB rows read from %s\n' % (rows, reference))

    if not rows:
        sys.stderr.write('cisco: no "INSERT INTO cemdb" rows found; is this the CEMDB SQL dump?\n')
        return 1

    source = 'Cisco Error Message Database (CEMDB), as distributed with php-syslog-ng (%s)' % reference
    collector.write('cisco', 'Cisco', records, args.output, source)

    return 0


if __name__ == '__main__':
    sys.exit(main())
