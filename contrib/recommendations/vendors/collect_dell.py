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
"""Build a Dell recommendation catalogue from the PowerEdge EEMI guide and the OS10 System Log Message Reference.

Sources:

- PowerEdge Servers Error and Event Messages Reference Guide (EEMI), iDRAC9 /
  Lifecycle Controller v6.x, PDF:
  https://dl.dell.com/content/manual64973867-poweredge-servers-error-and-event-messages-reference-guide.pdf
  (web version: https://www.dell.com/support/manuals/en-us/idrac9-lifecycle-controller-v6.x-series/error_event_message_guide/Getting-help)
- Dell SmartFabric OS10 System Log Message Reference, PDF:
  https://dl.dell.com/content/manual23434279-dell-smartfabric-os10-system-log-message-reference.pdf
  (web version: https://www.dell.com/support/manuals/en-us/smartfabric-os10-emp-partner/os10-syslog-reference-guide/view-system-logs)

Getting the documents: dl.dell.com's robots.txt only admits robots to /manuals
and /topicspdf, and www.dell.com/support/manuals answers scripts with 403, so the
collector cannot download either guide itself. It tries (robots.txt is checked
first) and, when refused, asks for the files. Download the two PDFs above with a
browser and pass them with --pdf and --os10-pdf, or put them (and/or OS10 topic
pages saved from www.dell.com with "Save Page As", .html) into a directory and
pass --from DIR. PDFs are recognised by their title, whatever their file name.

Identifiers:

- EEMI: the MessageID, as iDRAC sends it in its remote syslog messages
  ("... MessageID: PSU0003, Message: ..." gives PSU0003). Only MessageIDs whose
  applicable alert types include Remote System Log are kept; if an ID appears
  more than once, the first occurrence wins. Severity: Critical 2, Warning 4,
  Informational 6. The explanation is the Detailed Description and the action the
  Recommended Response Action; IDs without a description keep only the action.
  The reference is the PDF URL with the page number (#page=N).
- OS10: %EVENT_NAME ("%log-alert:EQM_MORE_PSU_FAULT: ..." -> %EQM_MORE_PSU_FAULT;
  the plugin also tries the bare form). For INFRA_AFS sub-events the second token
  is used, without the % (%INFRA_AFS:MAC_LEARN_LIMIT_VIOLATION: ... gives
  MAC_LEARN_LIMIT_VIOLATION); event names given without message text (VRRP_STATE)
  use the name as the message.
  Rows sharing an event name are merged: message variants joined with " | ",
  distinct descriptions and actions concatenated, worst severity kept. Severity:
  CRITICAL 2, ERROR 3, WARNING 4, INFORMATIONAL 5 (OS10 sends informational
  events as %log-notice). Rows without an event name (CLI errors, alarm text)
  are skipped.

Known gaps: Networking OS9 has no public message reference (the old catalogue
had 4 records taken from a configuration guide); it is not collected. PowerSwitch
N-series (OS6) messages have no stable identifiers and are not collected. Saved
OS10 HTML pages are parsed generically (4-column tables: message, severity,
description, action) because the live pages cannot be fetched by scripts.
Extracting text from the ~3,900-page EEMI PDF takes about 5 minutes; the text is
cached under --cache, so later runs are fast.

Usage:
  contrib/recommendations/vendors/collect_dell.py -o /some/dir/dell.json.gz \\
      --pdf ~/Downloads/manual64973867-...-reference-guide.pdf \\
      --os10-pdf ~/Downloads/manual23434279-dell-smartfabric-os10-system-log-message-reference.pdf
  contrib/recommendations/vendors/collect_dell.py -o /some/dir/dell.json.gz --from ~/Downloads/dell-docs
"""

import hashlib
import html
import html.parser
import json
import os
import re
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import collector  # noqa: E402

EEMI_URL = 'https://dl.dell.com/content/manual64973867-poweredge-servers-error-and-event-messages-reference-guide.pdf'
OS10_URL = 'https://dl.dell.com/content/manual23434279-dell-smartfabric-os10-system-log-message-reference.pdf'
OS10_WEB = 'https://www.dell.com/support/manuals/en-us/smartfabric-os10-emp-partner/os10-syslog-reference-guide/view-system-logs'

EEMI_SEVERITY = {'critical': 2, 'warning': 4, 'informational': 6, 'information': 6}
OS10_SEVERITY = {'CRITICAL': 2, 'ERROR': 3, 'MAJOR': 3, 'WARNING': 4, 'MINOR': 4, 'NOTICE': 5, 'INFORMATIONAL': 5,
                 'INFO': 5}

EEMI_LABELS = ['NOTE:', 'Message', 'Arguments', 'Detailed Description', 'Recommended Response Action', 'Category',
               'Severity', 'Trap/EventID', 'LCD Message', 'Redfish Event Type', 'Applicable Event or Alert Types']
EEMI_ID = re.compile(r'^([A-Z][A-Z0-9]*?)(\d{1,4})$')


def extra(parser):
    parser.add_argument('--pdf', help='EEMI guide PDF downloaded with a browser (see the module docstring)')
    parser.add_argument('--os10-pdf', help='OS10 System Log Message Reference PDF downloaded with a browser')
    parser.add_argument('--from', dest='source_dir',
                        help='directory with the PDFs and/or OS10 topic pages (.html) saved from a browser')


# --- PDF text -------------------------------------------------------------------------------------------------------

def pdf_pages(path, cache_dir, limit):
    """Return the text of each page (pypdf), cached by the file's SHA-256."""
    path = collector.local_path(path)
    cache_dir = collector.local_path(cache_dir)

    with open(path, 'rb') as fh:
        digest = hashlib.sha256(fh.read()).hexdigest()

    cached = os.path.join(cache_dir, 'pdf-%s.json' % digest)

    if os.path.exists(cached):
        with open(cached, encoding='utf-8') as fh:
            pages = json.load(fh)
        return pages[:limit] if limit else pages

    import pypdf

    reader = pypdf.PdfReader(path)
    count = len(reader.pages)
    pages = []

    for number in range(min(count, limit) if limit else count):
        pages.append(reader.pages[number].extract_text() or '')

        if number and number % 250 == 0:
            sys.stderr.write('dell: %s: %d/%d pages\n' % (os.path.basename(path), number, count))

    if not limit:
        os.makedirs(cache_dir, exist_ok=True)
        with open(cached, 'w', encoding='utf-8') as fh:
            json.dump(pages, fh)

    return pages


def pdf_title(path):
    import pypdf

    try:
        reader = pypdf.PdfReader(path)
        title = (reader.metadata or {}).get('/Title') or ''

        if not title and reader.pages:
            title = reader.pages[0].extract_text() or ''
    except Exception as e:  # noqa: BLE001 - report unreadable files, keep going
        sys.stderr.write('dell: cannot read %s: %s\n' % (path, e))
        return ''

    return collector.clean(title)


# --- EEMI -----------------------------------------------------------------------------------------------------------

def eemi_records(pages, url):
    lines = []

    for number, text in enumerate(pages, 1):
        page_lines = [line.rstrip() for line in text.splitlines()]

        while page_lines and not page_lines[-1].strip():
            page_lines.pop()

        # Running footer: "<chapter title> <page>" or "<page> <chapter title>".
        if page_lines and re.match(r'^(%d\s.+|.+\s%d)$' % (number, number), page_lines[-1].strip()):
            page_lines.pop()

        lines.extend((number, line) for line in page_lines)

    starts = []

    for index, (number, line) in enumerate(lines):
        if EEMI_ID.match(line.strip()):
            following = ' '.join(text for _, text in lines[index + 1:index + 6])

            if 'Message ' in following and ('NOTE:' in following or following.lstrip().startswith('Message')):
                starts.append(index)

    records = []

    for position, start in enumerate(starts):
        end = starts[position + 1] if position + 1 < len(starts) else len(lines)
        identifier = lines[start][1].strip()
        fields = eemi_fields([text for _, text in lines[start + 1:end]])
        alerts = ' '.join(fields.get('Applicable Event or Alert Types', []))

        if 'Remote System Log' not in alerts:
            continue

        message = re.sub(r'\barg(\d+)\b', r'[arg\1]', collector.clean(' '.join(fields.get('Message', []))))
        message = re.sub(r'\[arg(\d+)\] ([.,;:)])', r'[arg\1]\2', message)
        description = collector.clean(' '.join(fields.get('Detailed Description', [])))
        action = collector.clean(' '.join(fields.get('Recommended Response Action', [])))
        severity = collector.clean(' '.join(fields.get('Severity', []))).lower()

        records.append({
            'identifier': identifier,
            'component': EEMI_ID.match(identifier).group(1),
            'severity': EEMI_SEVERITY.get(severity.split(' ')[0] if severity else ''),
            'message': message,
            'explanation': description,
            'recommended_action': action,
            'reference': '%s#page=%d' % (url, lines[start][0]),
        })

    return records


def eemi_fields(lines):
    """Split a message's lines into its labelled fields; labels must appear in guide order."""
    text = '\n'.join(lines)
    text = re.sub(r'(?m)^Recommended\s*\n\s*Response Action', 'Recommended Response Action', text)
    text = re.sub(r'(?m)^Applicable Event or\s*\n\s*Alert Types', 'Applicable Event or Alert Types', text)
    text = re.sub(r'(?m)^Detailed\s*\n\s*Description', 'Detailed Description', text)

    fields, current, order = {}, None, -1

    for line in text.split('\n'):
        stripped = line.strip()
        matched = None

        for rank, label in enumerate(EEMI_LABELS):
            if (stripped == label or stripped.startswith(label + ' ')) and \
                    (rank > order or (label == 'Applicable Event or Alert Types' and rank == order)):
                # "Message" also starts "LCD Message"-free lines such as "Message ID"; require the order.
                matched = (rank, label)
                break

        if matched:
            order, current = matched
            fields.setdefault(current, []).append(stripped[len(current):].strip())
        elif current:
            fields[current].append(stripped)

    return fields


# --- OS10 -----------------------------------------------------------------------------------------------------------

def os10_pdf_rows(path, limit):
    """Yield (page, [col1, severity, description, action]) table rows of the OS10 PDF, by character position."""
    from pdfminer.high_level import extract_pages
    from pdfminer.layout import LAParams, LTAnno, LTChar, LTTextLine

    row = None

    for number, page in enumerate(extract_pages(path, laparams=LAParams()), 1):
        if limit and number > limit:
            break

        lines = []

        def walk(node):
            for child in node:
                if isinstance(child, LTTextLine):
                    lines.append(child)
                elif hasattr(child, '__iter__'):
                    walk(child)

        walk(page)
        lines.sort(key=lambda line: (page.height - line.y1, line.x0))

        # Cells of one table line can sit a fraction of a point apart, so group lines by baseline first.
        groups = []

        for line in lines:
            top = page.height - line.y1

            if groups and top - groups[-1][0] < 3:
                groups[-1][1].append(line)
            else:
                groups.append((top, [line]))

        # Each page repeats the table header, so the columns are measured again per page.
        columns = None

        for top, group in groups:
            group.sort(key=lambda line: line.x0)
            texts = [line.get_text().strip() for line in group]

            if top > page.height - 50 or top < 50:
                continue

            if re.match(r'^Table \d+\.', texts[0]):
                if row and 'continued' not in texts[0].lower():
                    yield row
                    row = None
                continue

            if texts[0].lower() == 'system log message':
                columns = [line.x0 for line in group]
                continue

            if columns is None or len(columns) != 4 or texts == ['action']:
                continue

            if group[0].x0 < columns[0] - 1.5:
                if row:
                    yield row
                    row = None
                columns = None
                continue

            cells = ['', '', '', '']

            for line in group:
                cell = 0

                for child in line:
                    if isinstance(child, LTChar):
                        cell = sum(1 for x in columns[1:] if child.x0 >= x - 2)
                        cells[cell] += child.get_text()
                    elif isinstance(child, LTAnno):
                        cells[cell] += child.get_text()

            cells = [collector.clean(c) for c in cells]
            level = cells[1].split(' ')[0] if cells[1] else ''

            if level in OS10_SEVERITY:
                if row:
                    yield row
                row = (number, [[c] if c else [] for c in cells])
            elif row:
                for index, value in enumerate(cells):
                    if value:
                        row[1][index].append(value)

    if row:
        yield row

class TableParser(html.parser.HTMLParser):
    """Collect the rows of every table in a saved HTML page, plus the page URL."""

    def __init__(self):
        super().__init__(convert_charrefs=True)
        self.rows, self.row, self.cell, self.url, self.skip = [], None, None, '', 0

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)

        if tag in ('script', 'style'):
            self.skip += 1
        elif tag == 'tr':
            self.row = []
        elif tag in ('td', 'th') and self.row is not None:
            self.cell = []
        elif tag in ('br', 'p', 'li', 'div') and self.cell is not None:
            self.cell.append('\n')
        elif tag == 'link' and (attrs.get('rel') or '').lower() == 'canonical' and attrs.get('href'):
            self.url = self.url or attrs['href']
        elif tag == 'meta' and attrs.get('property') == 'og:url' and attrs.get('content'):
            self.url = self.url or attrs['content']

    def handle_endtag(self, tag):
        if tag in ('script', 'style'):
            self.skip = max(0, self.skip - 1)
        elif tag in ('td', 'th') and self.cell is not None and self.row is not None:
            self.row.append(''.join(self.cell))
            self.cell = None
        elif tag == 'tr' and self.row is not None:
            self.rows.append(self.row)
            self.row = None

    def handle_data(self, data):
        if self.cell is not None and not self.skip:
            self.cell.append(data)

    def handle_comment(self, data):
        match = re.search(r'saved from url=\(\d+\)(\S+)', data)

        if match:
            self.url = self.url or match.group(1)


def os10_html_rows(path):
    with open(path, encoding='utf-8', errors='replace') as fh:
        parser = TableParser()
        parser.feed(fh.read())

    rows = []

    for cells in parser.rows:
        if len(cells) == 4 and cells[1].strip().split(' ')[0].upper() in OS10_SEVERITY:
            rows.append([[line for line in (c.strip() for c in cell.split('\n')) if line] for cell in cells])

    return parser.url or OS10_WEB, rows


def join_lines(lines, name_zone=False):
    """Join wrapped cell lines: hyphenated breaks and broken event names are joined without a space."""
    text = ''

    for line in lines:
        line = line.strip()

        if not text:
            text = line
        elif text.endswith('-') and not text.endswith(' -'):
            text += line
        elif name_zone and ' ' not in text and re.match(r'[A-Z0-9_-]$', text[-1]) and re.match(r'^[A-Z0-9_-]* ?:', line):
            text += line
        else:
            text += ' ' + line

    return collector.clean(text)


def os10_records(rows):
    """rows: (reference, [col1 lines, severity lines, description lines, action lines]); merge by event name."""
    merged, order = {}, []

    for reference, cells in rows:
        first = join_lines(cells[0], name_zone=True)
        match = re.match(r'^([A-Z][A-Z0-9_-]*[A-Z0-9_])(?:\s*:\s*(.*))?$', first)

        if not match:
            continue

        name, message = match.group(1), match.group(2) if match.group(2) is not None else match.group(1)
        prefix = '%'

        # INFRA_AFS sub-events follow "%INFRA_AFS:", so the syslog line carries them as a bare word.
        if name == 'INFRA_AFS':
            sub = re.match(r'^([A-Z][A-Z0-9_-]*[A-Z0-9_])\s*:\s*(.*)$', message)

            if not sub:
                continue
            name, message, prefix = sub.group(1), sub.group(2), ''
        elif message.startswith('INFRA_AFS:'):
            prefix = ''

        message = re.sub(r'<\s*([^<>]*?)\s*>', r'[\1]', message)
        level = join_lines(cells[1]).split(' ')[0].upper()
        description = join_lines(cells[2])
        action = join_lines(cells[3])

        if name not in merged:
            order.append(name)
            merged[name] = {'identifier': prefix + name, 'component': re.split(r'[_-]', name)[0], 'severity': None,
                            'messages': [], 'explanations': [], 'actions': [], 'reference': reference}
        record = merged[name]

        for key, value in (('messages', message), ('explanations', description), ('actions', action)):
            if value and value not in record[key]:
                record[key].append(value)

        severity = OS10_SEVERITY.get(level)

        if severity is not None and (record['severity'] is None or severity < record['severity']):
            record['severity'] = severity

    records = []

    for name in order:
        record = merged[name]
        records.append({
            'identifier': record['identifier'], 'component': record['component'], 'severity': record['severity'],
            'message': ' | '.join(record['messages']), 'explanation': ' '.join(record['explanations']),
            'recommended_action': ' '.join(record['actions']), 'reference': record['reference'],
        })

    return records


# --- main -----------------------------------------------------------------------------------------------------------

def fetch_pdf(fetch, url, cache_dir, name):
    """Try to download a guide; return a local path, or None when the site refuses scripts."""
    try:
        body = fetch.get(url, binary=True)
    except PermissionError as e:
        sys.stderr.write('dell: %s\n' % e)
        return None
    except Exception as e:  # noqa: BLE001 - HTTP 403 and similar
        sys.stderr.write('dell: cannot download %s: %s\n' % (url, e))
        return None

    path = collector.local_path(os.path.join(cache_dir, name))

    with open(path, 'wb') as fh:
        fh.write(body)

    return path


def main():
    args = collector.arguments(__doc__.splitlines()[0], extra)
    cache_dir = collector.local_path(os.path.join(args.cache, 'dell'))
    os.makedirs(cache_dir, exist_ok=True)
    eemi_pdf, os10_pdf, html_pages = args.pdf, args.os10_pdf, []

    if args.source_dir:
        for root, _, files in os.walk(collector.local_path(args.source_dir)):
            for name in sorted(files):
                path = os.path.join(root, name)

                if name.lower().endswith('.pdf'):
                    title = pdf_title(path).lower()

                    if 'error and event messages' in title and not eemi_pdf:
                        eemi_pdf = path
                    elif 'system log message reference' in title and not os10_pdf:
                        os10_pdf = path
                    else:
                        sys.stderr.write('dell: ignoring %s (not the EEMI or OS10 log reference)\n' % path)
                elif name.lower().endswith(('.html', '.htm')):
                    html_pages.append(path)

    if not (eemi_pdf or os10_pdf or html_pages):
        fetch = collector.fetcher(args, 'dell')
        eemi_pdf = fetch_pdf(fetch, EEMI_URL, cache_dir, 'eemi.pdf')
        os10_pdf = fetch_pdf(fetch, OS10_URL, cache_dir, 'os10.pdf')

        if not (eemi_pdf or os10_pdf):
            sys.stderr.write(
                'dell: Dell does not allow scripts to download these guides. Download them with a browser:\n'
                '  %s\n  %s\nand run again with --pdf FILE --os10-pdf FILE, or --from DIR.\n' % (EEMI_URL, OS10_URL))
            return 2

    records, sources = [], []

    if eemi_pdf:
        pages = pdf_pages(eemi_pdf, cache_dir, args.limit)
        found = eemi_records(pages, EEMI_URL)
        sys.stderr.write('dell: EEMI: %d pages, %d Remote System Log messages\n' % (len(pages), len(found)))
        records.extend(found)
        sources.append('Dell PowerEdge Servers Error and Event Messages Reference Guide (%s)' % EEMI_URL)

    rows = []

    if os10_pdf:
        for number, cells in os10_pdf_rows(os10_pdf, args.limit):
            rows.append(('%s#page=%d' % (OS10_URL, number), cells))
        sources.append('Dell SmartFabric OS10 System Log Message Reference (%s)' % OS10_URL)

    for count, path in enumerate(sorted(html_pages)):
        if args.limit and count >= args.limit:
            break
        url, page_rows = os10_html_rows(path)
        rows.extend((url, cells) for cells in page_rows)

    if html_pages and not os10_pdf:
        sources.append('Dell SmartFabric OS10 System Log Message Reference (%s)' % OS10_WEB)

    if rows:
        found = os10_records(rows)
        sys.stderr.write('dell: OS10: %d table rows, %d event names\n' % (len(rows), len(found)))
        records.extend(found)

    collector.write('dell', 'Dell', records, args.output, '; '.join(sources))

    return 0


if __name__ == '__main__':
    sys.exit(main())
