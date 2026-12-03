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
"""Convert a systemd journal message catalog into syslog-recommendations JSON.

The input is a catalog source file in the format documented at
https://systemd.io/CATALOG/, such as systemd's catalog/systemd.catalog.in.
Only untranslated entries (no locale after the message ID) are converted.
Each MESSAGE_ID becomes the identifier, the Subject the message and the
prose payload the explanation; an entry without prose uses its Subject as the
explanation. The output is the input of build_catalogues.py linux.

Usage: extract_systemd_catalog.py REFERENCE_URL < systemd.catalog.in > linux.json
"""

import io
import json
import re
import sys

SEPARATOR = re.compile(r'^-- ([0-9a-f]{32})(?: (\S+))?\s*$')
HEADER    = re.compile(r'^([A-Za-z][A-Za-z-]*):\s*(.*)$')


def entries(lines):
    entry = None

    for line in lines:
        line = line.rstrip('\n')

        if line.startswith('#'):
            continue

        match = SEPARATOR.match(line)

        if match:
            if entry is not None:
                yield entry
            entry = {'id': match.group(1), 'locale': match.group(2), 'headers': [], 'body': [], 'in_body': False}
            continue

        if entry is None:
            continue

        if not entry['in_body']:
            if line.strip() == '':
                entry['in_body'] = True
                continue

            header = HEADER.match(line)

            if header:
                entry['headers'].append((header.group(1), header.group(2).strip()))
            continue

        entry['body'].append(line)

    if entry is not None:
        yield entry


def paragraphs(lines):
    """Join the 76-column wrapped prose into paragraphs separated by blank lines."""
    out, current = [], []

    for line in lines + ['']:
        if line.strip() == '':
            if current:
                out.append(' '.join(current))
            current = []
        else:
            current.append(line.strip())

    return '\n\n'.join(out)


def convert(source, reference):
    records = []

    for entry in entries(source):
        if entry['locale']:
            continue

        headers = entry['headers']
        first   = {name: value for name, value in reversed(headers)}
        subject = first.get('Subject', '')
        docs    = [value for name, value in headers if name == 'Documentation' and value]
        # Some entries, mostly fatal PID 1 errors, have a Subject and no prose.
        text    = paragraphs(entry['body']) or (subject.rstrip('.') + '.' if subject else '')

        if docs:
            text += '\n\nDocumentation: ' + ', '.join(docs)

        records.append({
            'vendor': 'Linux',
            'identifier': entry['id'],
            'component': first.get('Defined-By', 'systemd'),
            'severity': None,
            'message': subject,
            'explanation': text,
            'recommended_action': '',
            'reference': reference,
        })

    return {'format': 'syslog-recommendations', 'version': 1, 'recommendations': records}


def main(argv):
    if len(argv) != 2:
        sys.stderr.write(__doc__)
        return 2

    data = convert(io.TextIOWrapper(sys.stdin.buffer, encoding='utf-8'), argv[1])
    json.dump(data, sys.stdout, indent=2, ensure_ascii=False)
    sys.stdout.write('\n')

    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
